#include "stratum.h"
#include "work.h"
#include "json.h"
#include "protocol/ethash/work.h"

#include <algos/progpow/zano/hash.h>
#include <cmath>

static bool zano_parse_hex(const char *value, char *out, size_t digits)
{
	if (!value) return false;
	if (!strncasecmp(value, "0x", 2)) value += 2;
	if (strlen(value) != digits || strspn(value, "0123456789abcdefABCDEF") != digits) return false;
	memcpy(out, value, digits);
	out[digits] = 0;
	string_lower(out);
	return true;
}

bool zano_build_block_blob(const string& templ, uint64_t nonce, string& blob)
{
	// Zano serializes major_version (one byte), followed by the fixed-width
	// little-endian uint64 nonce. Preserve every other byte of the node's blob.
	if (templ.size() < 18 || templ.size() % 2 ||
		strspn(templ.c_str(), "0123456789abcdefABCDEF") != templ.size())
		return false;
	blob = templ;
	static const char hex[] = "0123456789abcdef";
	for (int i = 0; i < 8; i++)
	{
		const uint8_t byte = nonce >> (8 * i);
		blob[2 + 2 * i] = hex[byte >> 4];
		blob[3 + 2 * i] = hex[byte & 15];
	}
	return true;
}

bool zano_submit_block(YAAMP_COIND *coind, YAAMP_JOB_TEMPLATE *templ, uint64_t nonce,
	char *blockhash, size_t blockhash_size)
{
	if (blockhash && blockhash_size) blockhash[0] = 0;
	string blob;
	if (!coind || !templ || !zano_build_block_blob(templ->zano_blob, nonce, blob))
		return false;
	const string params = "[\"" + blob + "\"]";
	json_value *json = rpc_call(&coind->rpc, "submitblock", params.c_str(), coind);
	if (!json) return false;
	json_value *res = json_get_object(json, "result");
	const char *status = res ? json_get_string(res, "status") : NULL;
	const bool accepted = status && !strcmp(status, "OK");
	json_value_free(json);
	if (!accepted) return false;

	// submitblock returns status only. Resolve the canonical id at this height
	// for pool accounting, checking nonce and parent before recording it.
	char query[64];
	snprintf(query, sizeof(query), "{\"height\":%d}", templ->height);
	json = rpc_call(&coind->rpc, "getblockheaderbyheight", query, coind);
	if (json)
	{
		res = json_get_object(json, "result");
		json_value *header = res ? json_get_object(res, "block_header") : NULL;
		char hash[65];
		const char *parent = header ? json_get_string(header, "prev_hash") : NULL;
		if (header && json_get_int(header, "height") == templ->height &&
			(uint64_t) json_get_int(header, "nonce") == nonce &&
			parent && !strcasecmp(parent, templ->prevhash_hex) &&
			zano_parse_hex(json_get_string(header, "hash"), hash, 64) &&
			blockhash && blockhash_size)
			snprintf(blockhash, blockhash_size, "%s", hash);
		json_value_free(json);
	}
	return true;
}

bool zano_build_template(YAAMP_COIND *coind, YAAMP_JOB_TEMPLATE *templ)
{
	if (!coind || !templ)
		return false;

	char params[1024];
	memset(params, 0, sizeof(params));
	STRFMT(params, "{\"wallet_address\":\"%s\",\"pos_block\":false}", coind->wallet);

	json_value *json = rpc_call(&coind->rpc, "getblocktemplate", params, coind);
	if (!json)
	{
		debuglog("%s: getblocktemplate failed\n", coind->symbol);
		return false;
	}

	json_value *res = json_get_object(json, "result");
	if (!res)
	{
		json_value_free(json);
		return false;
	}

	const char *status = json_get_string(res, "status");
	if (!status || strcmp(status, "OK"))
	{
		json_value_free(json);
		return false;
	}

	templ->height = (int) json_get_int(res, "height");
	const char *header_hash = json_get_string(res, "header_hash");
	const char *seed = json_get_string(res, "seed");
	const char *difficulty = json_get_string(res, "difficulty");
	const char *blob = json_get_string(res, "blocktemplate_blob");
	char header_hex[65], seed_hex[65], parent_hex[65];
	// Some daemons encode difficulty as a JSON number rather than a string.
	char difficulty_number[32];
	if (!difficulty && json_get_int(res, "difficulty") > 0)
	{
		snprintf(difficulty_number, sizeof(difficulty_number), "%lld",
			(long long) json_get_int(res, "difficulty"));
		difficulty = difficulty_number;
	}
	const double diff = difficulty ? strtod(difficulty, NULL) : 0;
	if (templ->height < 0 || !(diff >= 1) || !std::isfinite(diff) ||
		!zano_parse_hex(header_hash, header_hex, 64) ||
		!zano_parse_hex(seed, seed_hex, 64) ||
		!zano_parse_hex(json_get_string(res, "prev_hash"), parent_hex, 64) ||
		!blob || strlen(blob) < 18 || strlen(blob) % 2 ||
		strspn(blob, "0123456789abcdefABCDEF") != strlen(blob))
	{
		json_value_free(json);
		return false;
	}
	templ->header_hash = uint256S(header_hex);
	snprintf(templ->eth_header, sizeof(templ->eth_header), "0x%s", header_hex);
	snprintf(templ->eth_seed, sizeof(templ->eth_seed), "0x%s", seed_hex);
	snprintf(templ->eth_target, sizeof(templ->eth_target), "%s", difficulty);
	snprintf(templ->prevhash_hex, sizeof(templ->prevhash_hex), "%s", parent_hex);
	templ->zano_blob = blob;

	templ->txcount = 0;
	templ->created = time(NULL);
	zano_update_epoch(coind->id, templ->height);

	json_value_free(json);
	return true;
}

bool zano_submit(YAAMP_CLIENT *client, json_value *json_params)
{
	if (!json_params || json_params->type != json_array ||
		json_params->u.array.length != 5 || !valid_string_params(json_params))
	{
		debuglog("%s - %s bad message\n", client->username, client->sock->ip);
		client->submit_bad++;
		return false;
	}

	int jobid = htoi(json_params->u.array.values[1]->u.string.ptr);

	char nonce[128], header[128], mixhash[128];
	memset(nonce, 0, sizeof(nonce));
	memset(header, 0, sizeof(header));
	memset(mixhash, 0, sizeof(mixhash));

	if (!zano_parse_hex(json_params->u.array.values[2]->u.string.ptr, nonce, 16) ||
		!zano_parse_hex(json_params->u.array.values[3]->u.string.ptr, header, 64) ||
		!zano_parse_hex(json_params->u.array.values[4]->u.string.ptr, mixhash, 64))
	{
		client_send_error(client, 20, "Invalid submit");
		client->submit_bad++;
		return true;
	}

	YAAMP_JOB *job = (YAAMP_JOB *) object_find(&g_list_job, jobid, true);
	if (!job)
	{
		client_submit_error(client, NULL, 21, "Invalid job id", header, (char *)"", nonce);
		return true;
	}
	if (job->deleted)
	{
		client_send_result(client, "true");
		object_unlock(job);
		return true;
	}
	if (!job->coind || !job->templ)
	{
		object_unlock(job);
		return false;
	}

	YAAMP_JOB_TEMPLATE *templ = job->templ;
	YAAMP_COIND *coind = job->coind;
	int coinid = coind->id;

	char expected_header[65] = { 0 };
	snprintf(expected_header, sizeof(expected_header), "%s", templ->header_hash.ToString().c_str());
	string_lower(expected_header);
	if (strcmp(header, expected_header))
	{
		client_submit_error(client, job, 20, "Invalid header hash", header, templ->ntime, nonce);
		return true;
	}

	std::string mixhash_calc;
	std::string header_str(header);
	std::string nonce_str(nonce);
	uint256 hash = zano_hash(header_str, nonce_str, mixhash_calc, coinid, templ->height);

	if (mixhash_calc != std::string(mixhash))
	{
		client_submit_error(client, job, 25, "bad mix-hash", header, templ->ntime, nonce);
		return true;
	}

	double share_diff = zano_target_to_diff(hash);
	stratumlog("client %d on job %d sent diff %.3f powhash %s\n",
		client->userid, job->id, share_diff, hash.ToString().c_str());

	uint256 share_target = client->share_target;
	uint256 job_target;
	if (client_find_job_target(client, job->id, job_target) &&
		UintToArith256(job_target) > UintToArith256(share_target))
		share_target = job_target;

	const double network_diff = strtod(templ->eth_target, NULL);
	const bool block_candidate = network_diff > 0 && hash <= zano_diff_to_target(network_diff);
	if (hash > share_target && !block_candidate)
	{
		client_submit_error(client, job, 26, "Low difficulty share", header, templ->ntime, nonce);
		return true;
	}
	client->share_difficulty = zano_target_to_diff(share_target);

	const uint64_t nonce_value = strtoull(nonce, NULL, 16);
	CommonLock(&coind->mutex);
	const bool duplicate = std::find(templ->zano_submissions.begin(), templ->zano_submissions.end(),
		nonce_value) != templ->zano_submissions.end();
	if (!duplicate) templ->zano_submissions.push_back(nonce_value);
	CommonUnlock(&coind->mutex);
	if (duplicate)
	{
		client_submit_error(client, job, 22, "Duplicate share", header, templ->ntime, nonce);
		return true;
	}

	if (block_candidate && !job->block_found)
	{
		char blockhash[67] = { 0 };
		if (zano_submit_block(coind, templ, strtoull(nonce, NULL, 16),
			blockhash, sizeof(blockhash)))
		{
			job->block_found = true;
			stratumlog("*** ACCEPTED %s %d by %s (id: %d)\n",
				coind->name, templ->height, client->sock->ip, client->userid);

			if (blockhash[0])
			{
				block_add(client->userid, client->workerid, coind->id, templ->height,
					network_diff, share_diff, blockhash, blockhash, 0, client->solo);
				block_confirm(coind->id, blockhash);
			}
			else
			{
				debuglog("*** ACCEPTED %s %d but canonical block id unavailable\n",
					coind->symbol, templ->height);
			}
		}
		else
		{
			debuglog("*** REJECTED %s share, not enough work\n", coind ? coind->symbol : "?");
			rejectlog("REJECTED %s block %d\n", coind->symbol, templ->height);
		}
		job_signal();
	}

	client_send_result(client, "true");
	client_record_difficulty(client);
	client->submit_bad = 0;
	client->shares++;

	share_add(client, job, true, header, templ->ntime, nonce, share_diff, 0, templ->height);

	object_unlock(job);
	return true;
}
static void zano_work_result(YAAMP_JOB *job, YAAMP_CLIENT *client, char *result, size_t size)
{
	YAAMP_JOB_TEMPLATE *templ = job->templ;
	uint256 target = client->share_target;
	if (target.IsNull()) target = zano_diff_to_target(client->difficulty_actual);
	snprintf(result, size, "[\"%s\",\"%s\",\"0x%s\",\"0x%016llx\"]",
		templ->eth_header, templ->eth_seed, target.ToString().c_str(),
		(unsigned long long) templ->height);
}

void zano_job_mining_notify_buffer(YAAMP_JOB *job, YAAMP_CLIENT *client, char *buffer)
{
	if (!client->is_ethproxy)
	{
		ethash_job_mining_notify_buffer(job, client, buffer);
		return;
	}
	char result[512];
	zano_work_result(job, client, result, sizeof(result));
	snprintf(buffer, 1024, "{\"id\":0,\"jsonrpc\":\"2.0\",\"result\":%s,\"error\":null}\n", result);
}

bool zano_eth_get_work(YAAMP_CLIENT *client)
{
	if (!g_list_client.Find(client))
	{
		// Pool testers probe eth_getWork before login. Identify the reply as
		// ethproxy and close the rejected probe instead of leaving it idle
		// until the socket timeout. A real mining session must still log in.
		client->is_ethproxy = true;
		client_send_error(client, 20, "Not authorized");
		return false;
	}

	YAAMP_JOB *job = job_get_last_for_ethash(client);
	if (!job || !job->templ || !job->templ->eth_header[0])
	{
		client_send_error(client, 20, "No work available");
		return true;
	}

	char result[512];
	zano_work_result(job, client, result, sizeof(result));

	client_send_result(client, "%s", result);
	client->jobid_sent = job->id;
	client_record_job_target(client, job->id, client->share_target);
	return true;
}

bool zano_eth_submit_work(YAAMP_CLIENT *client, json_value *json_params)
{
	if (!g_list_client.Find(client))
	{
		client_send_error(client, 20, "Not authorized");
		return true;
	}
	if (!json_params || json_params->type != json_array ||
		json_params->u.array.length != 3 || !valid_string_params(json_params))
	{
		client->submit_bad++;
		client_send_result(client, "false");
		return true;
	}

	char nonce[17], header[65], mix[65];
	if (!zano_parse_hex(json_params->u.array.values[0]->u.string.ptr, nonce, 16) ||
		!zano_parse_hex(json_params->u.array.values[1]->u.string.ptr, header, 64) ||
		!zano_parse_hex(json_params->u.array.values[2]->u.string.ptr, mix, 64))
	{
		client->submit_bad++;
		client_send_result(client, "false");
		return true;
	}

	// Find the live job whose header matches.
	YAAMP_JOB *job = NULL;
	g_list_job.Enter();
	for (CLI li = g_list_job.last; li; li = li->prev)
	{
		YAAMP_JOB *candidate = (YAAMP_JOB *) li->data;
		if (!candidate || candidate->deleted || !candidate->templ || !candidate->templ->eth_header[0])
			continue;
		if (!strcasecmp(ethash_strip_prefix(candidate->templ->eth_header), header))
		{
			object_lock(candidate);
			job = candidate;
			break;
		}
	}
	g_list_job.Leave();

	if (!job)
	{
		client->submit_bad++;
		client_send_result(client, "false");
		return true;
	}

	char params[4096];
	memset(params, 0, sizeof(params));
	STRFMT(params, "[\"%s\",\"%x\",\"%s\",\"%s\",\"%s\"]",
		client->username ? client->username : "",
		job->id, nonce, header, mix);

	json_value *json2 = json_parse(params, strlen(params));
	if (!json2)
	{
		object_unlock(job);
		client->submit_bad++;
		client_send_result(client, "false");
		return true;
	}

	bool r = zano_submit(client, json2);
	json_value_free(json2);
	object_unlock(job);
	return r;
}
