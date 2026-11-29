// Veil sha256d, wire format of cpuminer-opt/ccminer -a sha256dv:
//   notify [job, version, dataHash, merkle_be, "", ntime, nbits, nonce_hi,
//           clean, height, txcount]
//   submit [worker, job, nonce_hi_le, ntime_le, nonce_lo_le]

#include "stratum.h"

static uint32_t le32_hex(const char *hex)
{
	unsigned char b[4];
	binlify(b, hex);
	return b[0] | (b[1] << 8) | (b[2] << 16) | ((uint32_t) b[3] << 24);
}

static void put_le32(uint8_t *p, uint32_t v)
{
	p[0] = v; p[1] = v >> 8; p[2] = v >> 16; p[3] = v >> 24;
}

bool sha256dv_build_header(const char *sharpcheader, uint32_t ntime, uint32_t nonce_lo,
	uint32_t nonce_hi, uint8_t header[80])
{
	if (!sharpcheader || strlen(sharpcheader) != 160) return false;
	binlify(header, sharpcheader);
	put_le32(header + 68, ntime);
	put_le32(header + 72, nonce_lo);
	put_le32(header + 76, nonce_hi);
	return true;
}

// start of the high nonce word per client and resend; miners count it up
// (threads, exhausted low words), 2048 steps before the next range
uint32_t sha256dv_nonce_hi(const char *extranonce1, int gen)
{
	uint32_t e = (uint32_t) strtoul(extranonce1, NULL, 16);
	return ((e & 0xffff) << 16) | (((uint32_t) gen & 0x1f) << 11);
}

bool sha256dv_build_template(YAAMP_COIND *coind, YAAMP_JOB_TEMPLATE *templ)
{
	json_value *json = rpc_call(&coind->rpc, "getblocktemplate",
		"[{\"algo\":\"sha256d\",\"rules\":[\"segwit\"]}]", coind);
	if (!json) return false;

	json_value *res = json_get_object(json, "result");
	const char *header = res ? json_get_string(res, "sharpcheader") : NULL;
	const char *bits = res ? json_get_string(res, "bits") : NULL;
	const char *prev = res ? json_get_string(res, "previousblockhash") : NULL;
	if (!header || strlen(header) != 160 || !ishexa((char *) header, 160) ||
		!bits || strlen(bits) != 8 || !prev || strlen(prev) >= sizeof(templ->prevhash_hex))
	{
		// no sharpcheader: miningaddress missing in veil.conf, or an old node
		coind_error(coind, "getblocktemplate sharpcheader");
		json_value_free(json);
		return false;
	}

	uint8_t raw[80];
	binlify(raw, header);
	if (memcmp(raw + 72, "\0\0\0\0\0\0\0\0", 8))
	{
		coind_error(coind, "getblocktemplate sharpcheader nonce");
		json_value_free(json);
		return false;
	}

	snprintf(templ->veil_header, sizeof(templ->veil_header), "%s", header);
	snprintf(templ->version, sizeof(templ->version), "%08x",
		raw[0] | (raw[1] << 8) | (raw[2] << 16) | ((uint32_t) raw[3] << 24));
	snprintf(templ->ntime, sizeof(templ->ntime), "%08x",
		raw[68] | (raw[69] << 8) | (raw[70] << 16) | ((uint32_t) raw[71] << 24));
	snprintf(templ->nbits, sizeof(templ->nbits), "%s", bits);
	snprintf(templ->prevhash_hex, sizeof(templ->prevhash_hex), "%s", prev);
	string_be(templ->prevhash_hex, templ->prevhash_be);

	templ->height = (int) json_get_int(res, "height");
	templ->value = json_get_int(res, "coinbasevalue");
	json_value *txs = json_get_array(res, "transactions");
	templ->txcount = txs ? (int) txs->u.array.length : 0;
	templ->created = time(NULL);

	json_value_free(json);
	return templ->height > 0;
}

void sha256dv_job_mining_notify_buffer(YAAMP_JOB *job, YAAMP_CLIENT *client, char *buffer, int gen)
{
	YAAMP_JOB_TEMPLATE *templ = job->templ;
	char jobid[32];
	job_notify_id(jobid, job, gen);

	uint8_t raw[80];
	binlify(raw, templ->veil_header);
	char datahash[65], merkle_be[65];
	hexlify(datahash, raw + 4, 32);
	uint8_t merkle[32];
	for (int i = 0; i < 32; i++) merkle[i] = raw[67 - i];
	hexlify(merkle_be, merkle, 32);

	sprintf(buffer,
		"{\"id\":null,\"method\":\"mining.notify\",\"params\":"
		"[\"%s\",%u,\"%s\",\"%s\",\"\",%u,\"%s\",%u,true,%d,%d]}\n",
		jobid, (uint32_t) strtoul(templ->version, NULL, 16), datahash, merkle_be,
		(uint32_t) strtoul(templ->ntime, NULL, 16), templ->nbits,
		sha256dv_nonce_hi(client->extranonce1, gen), templ->height, templ->txcount + 1);
}

// id of our block: the one at this height with our sha256d PoW hash
static bool sha256dv_block_id(YAAMP_COIND *coind, int height, const char *powhash_be,
	char *out, size_t size)
{
	char params[192];
	snprintf(params, sizeof(params), "[%d]", height);
	json_value *json = rpc_call(&coind->rpc, "getblockhash", params, coind);
	const char *hash = json ? json_get_string(json, "result") : NULL;
	if (!hash || strlen(hash) != 64)
	{
		if (json) json_value_free(json);
		return false;
	}
	char blockhash[65];
	snprintf(blockhash, sizeof(blockhash), "%s", hash);
	json_value_free(json);

	snprintf(params, sizeof(params), "[\"%s\"]", blockhash);
	json = rpc_call(&coind->rpc, "getblock", params, coind);
	json_value *res = json ? json_get_object(json, "result") : NULL;
	const char *pow = res ? json_get_string(res, "sha256dproofofworkhash") : NULL;
	bool ours = pow && !strcasecmp(pow, powhash_be);
	if (ours) snprintf(out, size, "%s", blockhash);
	if (json) json_value_free(json);
	return ours;
}

static void sha256dv_check_block(YAAMP_CLIENT *client, YAAMP_JOB *job, const uint8_t hash[32],
	uint32_t nonce_lo, uint32_t nonce_hi)
{
	YAAMP_JOB_TEMPLATE *templ = job->templ;
	YAAMP_COIND *coind = job->coind;
	if (!coind || job->block_found || job->deleted) return;

	arith_uint256 target;
	bool negative = false, overflow = false;
	target.SetCompact((uint32_t) strtoul(templ->nbits, NULL, 16), &negative, &overflow);
	uint256 h;
	memcpy(h.begin(), hash, 32);
	if (negative || overflow || UintToArith256(h) > target) return;

	char powhash_be[65], hex[65];
	hexlify(hex, hash, 32);
	string_be(hex, powhash_be);

	// ntime is the job's (checked on submit), so sharpcsb needs no ntime
	char params[512];
	snprintf(params, sizeof(params), "[\"%s\",\"%s\",\"%08x%08x\"]",
		templ->veil_header, powhash_be, nonce_hi, nonce_lo);

	json_value *json = rpc_call(&coind->rpc, "sharpcsb", params, coind);
	json_value *res = json ? json_get_object(json, "result") : NULL;
	bool accepted = res && res->type == json_boolean && res->u.boolean;
	if (!accepted)
	{
		const char *err = res && res->type == json_string ? res->u.string.ptr : "no result";
		debuglog("*** REJECTED %s block %d (%s)\n", coind->symbol, templ->height, err);
		rejectlog("REJECTED %s block %d\n", coind->symbol, templ->height);
	}
	if (json) json_value_free(json);
	if (!accepted) return;

	job->block_found = true;
	stratumlog("*** ACCEPTED %s %d by %s (id: %d)\n",
		coind->name, templ->height, client->sock->ip, client->userid);

	char blockid[65] = { 0 };
	uint64_t hash_int = get_hash_difficulty((unsigned char *) hash);
	uint64_t coin_target = decode_compact(templ->nbits, 25);
	if (sha256dv_block_id(coind, templ->height, powhash_be, blockid, sizeof(blockid)))
	{
		block_add(client->userid, client->workerid, coind->id, templ->height,
			target_to_diff_coin(coin_target, coind->powlimit_bits - 16),
			target_to_diff_coin(hash_int, coind->powlimit_bits - 16),
			blockid, powhash_be, 0, client->solo);
		block_confirm(coind->id, blockid);
	}
	else
		debuglog("*** ACCEPTED %s %d but not found at that height\n", coind->symbol, templ->height);
	job_signal();
}

bool sha256dv_submit(YAAMP_CLIENT *client, json_value *json_params)
{
	char empty[1] = { 0 };
	if (!json_params || json_params->type != json_array || json_params->u.array.length < 5 ||
		!valid_string_params(json_params) || strlen(json_params->u.array.values[1]->u.string.ptr) > 32)
	{
		client_submit_error(client, NULL, 20, "Invalid submit", empty, empty, empty);
		return true;
	}

	char nonce_hi_hex[16], ntime_hex[16], nonce_lo_hex[16];
	snprintf(nonce_hi_hex, sizeof(nonce_hi_hex), "%s", json_params->u.array.values[2]->u.string.ptr);
	snprintf(ntime_hex, sizeof(ntime_hex), "%s", json_params->u.array.values[3]->u.string.ptr);
	snprintf(nonce_lo_hex, sizeof(nonce_lo_hex), "%s", json_params->u.array.values[4]->u.string.ptr);
	string_lower(nonce_hi_hex); string_lower(ntime_hex); string_lower(nonce_lo_hex);
	if (strlen(nonce_hi_hex) != 8 || !ishexa(nonce_hi_hex, 8) || strlen(ntime_hex) != 8 ||
		!ishexa(ntime_hex, 8) || strlen(nonce_lo_hex) != 8 || !ishexa(nonce_lo_hex, 8))
	{
		client_submit_error(client, NULL, 20, "Invalid nonce or ntime", nonce_hi_hex, ntime_hex, nonce_lo_hex);
		return true;
	}

	const char *jobid_str = json_params->u.array.values[1]->u.string.ptr;
	const int jobid = htoi(jobid_str);
	const int gen = client_jobid_gen(jobid_str);
	YAAMP_JOB *job = (YAAMP_JOB *) object_find(&g_list_job, jobid, true);
	if (!job)
	{
		client_submit_error(client, NULL, 21, "Invalid job id", nonce_hi_hex, ntime_hex, nonce_lo_hex);
		return true;
	}
	if (job->deleted)
	{
		client_send_result(client, "true");
		object_unlock(job);
		return true;
	}

	YAAMP_JOB_TEMPLATE *templ = job->templ;
	const uint32_t nonce_hi = le32_hex(nonce_hi_hex);
	const uint32_t ntime = le32_hex(ntime_hex);
	const uint32_t nonce_lo = le32_hex(nonce_lo_hex);

	uint8_t header[80], hash[32];
	if (!templ || !sha256dv_build_header(templ->veil_header, ntime, nonce_lo, nonce_hi, header))
	{
		client_submit_error(client, job, 20, "Invalid job", nonce_hi_hex, ntime_hex, nonce_lo_hex);
		return true;
	}
	if (ntime != (uint32_t) strtoul(templ->ntime, NULL, 16))
	{
		client_submit_error(client, job, 23, "Invalid ntime", nonce_hi_hex, ntime_hex, nonce_lo_hex);
		return true;
	}
	// every client hashes the same header: a share counts once per job
	if (share_find(job->id, nonce_hi_hex, ntime_hex, nonce_lo_hex, NULL))
	{
		client_submit_error(client, job, 22, "Duplicate share", nonce_hi_hex, ntime_hex, nonce_lo_hex);
		return true;
	}

	sha256_double_hash((const char *) header, (char *) hash, 80);

	uint64_t hash_int = get_hash_difficulty(hash);
	uint64_t coin_target = decode_compact(templ->nbits, 25);
	client->submit_share_diff = target_to_diff(hash_int);
	client->share_difficulty = client_share_difficulty(client, job, gen);
	uint64_t user_target = share_to_target(client->share_difficulty) * g_current_algo->diff_multiplier;
	if (hash_int / 0x10000 > user_target && hash_int > coin_target)
	{
		client_submit_error(client, job, 26, "Low difficulty share", nonce_hi_hex, ntime_hex, nonce_lo_hex);
		return true;
	}

	sha256dv_check_block(client, job, hash, nonce_lo, nonce_hi);

	client_send_result(client, "true");
	client->submit_bad = 0;
	client->shares++;
	share_add(client, job, true, nonce_hi_hex, ntime_hex, nonce_lo_hex, target_to_diff(hash_int), 0, templ->height);
	client_log_submit(client, "accepted");
	client_vardiff_share(client, job, gen);

	object_unlock(job);
	return true;
}
