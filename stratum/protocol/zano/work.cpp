#include "stratum.h"
#include "work.h"
#include "json.h"
#include "protocol/ethash/work.h"

#include <algos/progpow/zano/hash.h>

bool ethash_submit_work(YAAMP_COIND *coind, int height, const char *nonce,
	const char *header, const char *mix, char *blockhash, size_t blockhash_size);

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

	if (header_hash)
	{
		templ->header_hash = uint256S(std::string(header_hash));
		snprintf(templ->eth_header, sizeof(templ->eth_header), "0x%s", header_hash);
	}
	if (seed)
		snprintf(templ->eth_seed, sizeof(templ->eth_seed), "0x%s", seed);
	if (difficulty)
		snprintf(templ->eth_target, sizeof(templ->eth_target), "%s", difficulty);
	if (blob)
		STRSET(templ->coinb1, blob);

	templ->txcount = 0;
	templ->created = time(NULL);

	json_value_free(json);
	return true;
}

bool zano_submit(YAAMP_CLIENT *client, json_value *json_params)
{
	if (json_params->u.array.length < 5 || !valid_string_params(json_params))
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

	int offset = 0;
	if (!memcmp(json_params->u.array.values[2]->u.string.ptr, "0x", 2))
		offset = 2;

	strncpy(nonce, json_params->u.array.values[2]->u.string.ptr + offset, 16);
	strncpy(header, json_params->u.array.values[3]->u.string.ptr + offset, 64);
	strncpy(mixhash, json_params->u.array.values[4]->u.string.ptr + offset, 64);

	string_lower(nonce);
	string_lower(header);
	string_lower(mixhash);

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

	if (strlen(nonce) != 16 || !ishexa(nonce, 16) ||
		strlen(header) != 64 || !ishexa(header, 64) ||
		strlen(mixhash) != 64 || !ishexa(mixhash, 64))
	{
		client_submit_error(client, job, 20, "Invalid submit", header, templ->ntime, nonce);
		object_unlock(job);
		return true;
	}

	char expected_header[65] = { 0 };
	snprintf(expected_header, sizeof(expected_header), "%s", templ->header_hash.ToString().c_str());
	string_lower(expected_header);
	if (strcmp(header, expected_header))
	{
		client_submit_error(client, job, 20, "Invalid header hash", header, templ->ntime, nonce);
		object_unlock(job);
		return true;
	}

	YAAMP_SHARE *share = share_find(job->id, header, mixhash, nonce, client->username);
	if (share)
	{
		client_submit_error(client, job, 22, "Duplicate share", header, templ->ntime, nonce);
		object_unlock(job);
		return true;
	}

	std::string mixhash_calc;
	std::string header_str(header);
	std::string nonce_str(nonce);
	uint256 hash = zano_hash(header_str, nonce_str, mixhash_calc, coinid, templ->height);

	if (mixhash_calc != std::string(mixhash))
	{
		client_submit_error(client, job, 25, "bad mix-hash", header, templ->ntime, nonce);
		object_unlock(job);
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

	if (hash > share_target)
	{
		client_submit_error(client, job, 26, "Low difficulty share", header, templ->ntime, nonce);
		object_unlock(job);
		return true;
	}

	double network_diff = 0;
	if (templ->eth_target[0])
		network_diff = strtod(templ->eth_target, NULL);
	// templ->eth_target stores decimal difficulty for Zano, not hex target.

	if (share_diff >= network_diff && network_diff > 0)
	{
		// Zano: forward the share through the node's eth_submitWork handler.
		// The daemon re-checks the proof (mix hash + difficulty) against the
		// block template and submits the block to the network when it beats the
		// network difficulty.
		char blockhash[67] = { 0 };
		if (coind && ethash_submit_work(coind, templ->height, nonce, header, mixhash,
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
				debuglog("*** ACCEPTED %s %d but no canonical block (uncle?)\n",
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
bool zano_eth_get_work(YAAMP_CLIENT *client)
{
	if (!g_list_client.Find(client))
	{
		client_send_error(client, 20, "Not authorized");
		return true;
	}

	YAAMP_JOB *job = job_get_last_for_ethash(client);
	if (!job || !job->templ || !job->templ->eth_header[0])
	{
		client_send_error(client, 20, "No work available");
		return true;
	}

	YAAMP_JOB_TEMPLATE *templ = job->templ;
	double network_diff = templ->eth_target[0] ? strtod(templ->eth_target, NULL) : 1.0;
	uint256 target = zano_diff_to_target(network_diff);

	// Zano eth_getWork returns [header_hash, seed, target_boundary, height],
	// matching the Zano stratum server reference implementation. All values are
	// "0x"-prefixed hex strings; the target boundary and the height travel
	// byte-reversed (big-endian) as the daemon does.
	char result[1024];
	char target_hex[80];
	char height_hex[32];
	snprintf(target_hex, sizeof(target_hex), "0x%s", target.ToString().c_str());
	snprintf(height_hex, sizeof(height_hex), "0x%016llx", (unsigned long long) templ->height);

	snprintf(result, sizeof(result),
		"[\"%s\",\"%s\",\"%s\",\"%s\"]",
		templ->eth_header,
		templ->eth_seed,
		target_hex,
		height_hex);

	client_send_result(client, "%s", result);
	client->jobid_sent = job->id;
	return true;
}

bool zano_eth_submit_work(YAAMP_CLIENT *client, json_value *json_params)
{
	if (!json_params || json_params->type != json_array ||
		json_params->u.array.length < 3 || !valid_string_params(json_params))
	{
		client->submit_bad++;
		client_send_result(client, "false");
		return true;
	}

	const char *nonce_part = (char *) json_params->u.array.values[0]->u.string.ptr;
	const char *header = (char *) json_params->u.array.values[1]->u.string.ptr;
	const char *mix_part = (char *) json_params->u.array.values[2]->u.string.ptr;

	char nonce[20] = { 0 };
	snprintf(nonce, sizeof(nonce), "%s", nonce_part);
	if (strlen(nonce) > 16)
		nonce[16] = 0;

	// Find the live job whose header matches.
	YAAMP_JOB *job = NULL;
	g_list_job.Enter();
	for (CLI li = g_list_job.first; li; li = li->next)
	{
		YAAMP_JOB *candidate = (YAAMP_JOB *) li->data;
		if (!candidate || !candidate->templ || !candidate->templ->eth_header[0])
			continue;
		const char *h = header;
		if (!strncasecmp(h, "0x", 2)) h += 2;
		if (strcasecmp(candidate->templ->eth_header + (candidate->templ->eth_header[0]=='0'&& (candidate->templ->eth_header[1]=='x'||candidate->templ->eth_header[1]=='X')?2:0), h) == 0)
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
		job->id, nonce, header, mix_part);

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
