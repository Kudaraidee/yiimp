
#include "stratum.h"
#include "algos/progpow/emberpow.h"
#include "algos/progpow/kawpow/helpers.hpp"
#include "protocol/zano/work.h"

void coind_getauxblock(YAAMP_COIND *coind)
{
	if(!coind->isaux) return;

	json_value *json = NULL;
	if((strcmp(coind->symbol, "XMY") == 0) ||
	   (strcmp(coind->symbol2, "XMY") == 0) ||
       (strcmp(coind->symbol, "QBC") == 0) ||
       (strcmp(coind->symbol2, "QBC") == 0) ||
       (strcmp(coind->symbol, "EAC") == 0) ||
	   (strcmp(coind->symbol, "LCN") == 0)) {
		static char wallet_address[1028];
		if (coind->wallet) STRFMT(wallet_address, "[\"%s\"]", coind->wallet);

		json = rpc_call(&coind->rpc, "createauxblock", wallet_address, coind);
		if(!json)
		{
			coind_error(coind, "coind_createauxblock");
			return;
		}
	}
	else {
		json = rpc_call(&coind->rpc, "getauxblock", "[]", coind);
		if(!json)
		{
			coind_error(coind, "coind_getauxblock");
			return;
		}
	}

	json_value *json_result = json_get_object(json, "result");
	if(!json_result)
	{
		json_value_free(json);
		coind_error(coind, "coind_getauxblock");
		return;
	}

	CommonLock(&coind->aux_mutex);
//	coind->aux.height = coind->height+1;
	coind->aux.chainid = json_get_int(json_result, "chainid");

	const char *p = json_get_string(json_result, "target");
	if (!p) p = json_get_string(json_result, "_target");
	if(p) STRSET(coind->aux.target, p);

	p = json_get_string(json_result, "hash");
	if(p) STRSET(coind->aux.hash, p);

	coind->aux.skip_submitblock = json_get_bool(json_result, "mining_disabled");

	CommonUnlock(&coind->aux_mutex);
//	if(strcmp(coind->symbol, "UNO") == 0)
//	{
//		string_be1(coind->aux.target);
//		string_be1(coind->aux.hash);
//	}

	json_value_free(json);
}

YAAMP_JOB_TEMPLATE *coind_create_template_memorypool(YAAMP_COIND *coind)
{
	json_value *json = rpc_call(&coind->rpc, "getmemorypool");
	if(!json || json->type == json_null)
	{
		coind_error(coind, "getmemorypool");
		return NULL;
	}

	json_value *json_result = json_get_object(json, "result");
	if(!json_result || json_result->type == json_null)
	{
		coind_error(coind, "getmemorypool");
		json_value_free(json);

		return NULL;
	}

	YAAMP_JOB_TEMPLATE *templ = new YAAMP_JOB_TEMPLATE();

	templ->created = time(NULL);
	templ->value = json_get_int(json_result, "coinbasevalue");
//	templ->height = json_get_int(json_result, "height");
	sprintf(templ->version, "%08x", (unsigned int)json_get_int(json_result, "version"));
	sprintf(templ->ntime, "%08x", (unsigned int)json_get_int(json_result, "time"));
	STRSET(templ->nbits, json_get_string(json_result, "bits"));
	STRSET(templ->prevhash_hex, json_get_string(json_result, "previousblockhash"));

	json_value_free(json);

	json = rpc_call(&coind->rpc, "getmininginfo", "[]");
	if(!json || json->type == json_null)
	{
		coind_error(coind, "coind getmininginfo");
		return NULL;
	}

	json_result = json_get_object(json, "result");
	if(!json_result || json_result->type == json_null)
	{
		coind_error(coind, "coind getmininginfo");
		json_value_free(json);

		return NULL;
	}

	templ->height = json_get_int(json_result, "blocks")+1;
	json_value_free(json);

	coind_getauxblock(coind);

	coind->usememorypool = true;
	return templ;
}

// a bounded write (strsafe.h) was refused: the template is incomplete
static YAAMP_JOB_TEMPLATE *coind_drop_overflowed(YAAMP_COIND *coind, YAAMP_JOB_TEMPLATE *templ)
{
	if (!templ || !str_overflows) return templ;
	stratumlog("%s: template dropped, RPC value too long\n", coind->symbol);
	for (int i = 0; i < templ->auxs_size; i++)
		if (templ->auxs[i]) free(templ->auxs[i]);
	delete templ;
	return NULL;
}

////////////////////////////////////////////////////////////////////////////////////////////////////////////

static int decred_parse_header(YAAMP_JOB_TEMPLATE *templ, const char *header_hex, bool getwork)
{
	struct __attribute__((__packed__)) {
		uint32_t version;
		char prevblock[32];
		char merkleroot[32];
		char stakeroot[32];
		uint16_t votebits;
		char finalstate[6];
		uint16_t voters;
		uint8_t freshstake;
		uint8_t revoc;
		uint32_t poolsize;
		uint32_t nbits;
		uint64_t sbits;
		uint32_t height;
		uint32_t size;
		uint32_t ntime;
		uint32_t nonce;
		unsigned char extra[32];
		uint32_t stakever;
		uint32_t hashtag[3];
	} header;

	//debuglog("HEADER: %s\n", header_hex);

	// getwork data: 180-byte header plus 12 bytes BLAKE-256 padding (hashtag).
	// Decode at most sizeof(header), binlify() writes as much as the string holds.
	char hex[sizeof(header) * 2 + 1];
	snprintf(hex, sizeof(hex), "%s", header_hex);
	memset(&header, 0, sizeof(header));
	binlify((unsigned char*) &header, hex);
	if (getwork)
		templ->decred_data_len = std::min((int) (strlen(header_hex) / 2), (int) sizeof(header));

	templ->height = header.height;
	// reversed to tell its not a normal stratum coinbase
	sprintf(templ->version, "%08x", getwork ? bswap32(header.version) : header.version);
	sprintf(templ->ntime, "%08x", header.ntime);
	sprintf(templ->nbits, "%08x", header.nbits);

	templ->prevhash_hex[64] = '\0';
	uint32_t* prev32 = (uint32_t*) header.prevblock;
	for(int i=0; i < 8; i++)
		sprintf(&templ->prevhash_hex[i*8], "%08x", getwork ? prev32[7-i] : bswap32(prev32[7-i]));
	ser_string_be2(templ->prevhash_hex, templ->prevhash_be, 8);

	// store all other stuff
	memcpy(templ->header, &header, sizeof(header));

	return 0;
}

// decred getwork over stratum
YAAMP_JOB_TEMPLATE *decred_create_worktemplate(YAAMP_COIND *coind)
{
	char rpc_error[1024] = { 0 };
	#define GETWORK_RETRY_MAX 3
	int retry_cnt = GETWORK_RETRY_MAX;
retry:
	json_value *gw = rpc_call(&coind->rpc, "getwork", "[]");
	if(!gw || json_is_null(gw)) {
		usleep(500*YAAMP_MS); // too much connections ? no data received
		if (--retry_cnt > 0) {
			if (coind->rpc.curl)
				rpc_curl_get_lasterr(rpc_error, 1023);
			debuglog("%s getwork retry %d\n", coind->symbol, GETWORK_RETRY_MAX-retry_cnt);
			goto retry;
		}
		debuglog("%s error getwork %s\n", coind->symbol, rpc_error);
		return NULL;
	}
	json_value *gwr = json_get_object(gw, "result");
	if(!gwr) {
		debuglog("%s no getwork json result!\n", coind->symbol);
		return NULL;
	}
	else if (json_is_null(gwr)) {
		json_value *jr = json_get_object(gw, "error");
		if (!jr || json_is_null(jr)) return NULL;
		const char *err = json_get_string(jr, "message");
		if (err && !strcmp(err, "internal error")) {
			usleep(500*YAAMP_MS); // not enough voters (testnet)
			if (--retry_cnt > 0) {
				goto retry;
			}
			debuglog("%s getwork failed after %d tries: %s\n",
				coind->symbol, GETWORK_RETRY_MAX, err);
		}
		return NULL;
	}
	const char *header_hex = json_get_string(gwr, "data");
	if (!header_hex || !strlen(header_hex)) {
		debuglog("%s no getwork data!\n", coind->symbol);
		return NULL;
	}

	YAAMP_JOB_TEMPLATE *templ = new YAAMP_JOB_TEMPLATE();

	templ->created = time(NULL);

	decred_parse_header(templ, header_hex, true);
	json_value_free(gw);

	// coinb1: header bytes 36..180, extra data zeroed (extranonce1 at 144,
	// extranonce2 at 148); prevhash and ntime as raw header bytes
	unsigned char *hdr = (unsigned char *) templ->header;
	memset(hdr + 144, 0, 32);
	hexlify(templ->coinb1, hdr + 36, 180 - 36);
	templ->coinb2[0] = 0;
	hexlify(templ->prevhash_be, hdr + 4, 32);
	hexlify(templ->ntime, hdr + 136, 4);

	vector<string> txhashes;
	txhashes.push_back("");

	templ->txmerkles[0] = 0;
	templ->txcount = txhashes.size();
	templ->txsteps = merkle_steps(txhashes);
	txhashes.clear();

	return templ;
}

// for future decred real stratum
static void decred_fix_template(YAAMP_COIND *coind, YAAMP_JOB_TEMPLATE *templ, json_value *json)
{
	const char *header_hex = json_get_string(json, "header");
	if (!header_hex || !strlen(header_hex)) {
		stratumlog("decred error, no block header in json!\n");
		return;
	}

	// todo ?
	//  "mintime": 1455511962,
	//  "maxtime": 1455522081,

	decred_parse_header(templ, header_hex, false);
}

////////////////////////////////////////////////////////////////////////////////////////////////////////////

YAAMP_JOB_TEMPLATE *coind_create_template(YAAMP_COIND *coind)
{
	// An empty P2PKH payload produces a malformed coinbase. Do not issue
	// EmberPow work until the node-owned reward address has been resolved.
	if (is_emberpow && (!coind->wallet[0] || strlen(coind->script_pubkey) != 40 ||
		!ishexa(coind->script_pubkey, 40))) {
		coind_error(coind, "NEMB pool reward address is not configured");
		return NULL;
	}

	// Ethereum and NEB nodes have no getblocktemplate: work comes from
	// eth_getWork / the NEB work service, with the beneficiary set on the node.
	if (is_eth || is_nebhash || is_zano)
	{
		YAAMP_JOB_TEMPLATE *work_templ = new YAAMP_JOB_TEMPLATE();
		bool built = is_nebhash ? nebhash_build_template(coind, work_templ) :
			(is_zano ? zano_build_template(coind, work_templ) :
			ethash_build_template(coind, work_templ));
		if (!built)
		{
			delete work_templ;
			return NULL;
		}
		return work_templ;
	}

	if (is_sha256dv)
	{
		YAAMP_JOB_TEMPLATE *veil_templ = new YAAMP_JOB_TEMPLATE();
		if (!sha256dv_build_template(coind, veil_templ))
		{
			delete veil_templ;
			return NULL;
		}
		return veil_templ;
	}

	if(coind->usememorypool)
		return coind_create_template_memorypool(coind);

	char params[512];
	memset(params, 0, sizeof(params));

	if (is_firopow) {
		// Kiiro Core requires explicit segwit rule support in the GBT request.
		STRFMT(params, "[{\"mode\":\"template\",\"rules\":[\"segwit\"]},\"%s\"]", coind->wallet);
	}
	else if (is_randomscash || is_emberpow || is_fdcxhash) {
		strcpy(params, "[{\"rules\":[\"segwit\"]}]");
	}
	else if (is_homescrypt) {
		// Lumenite Core v1.2 requires both rule sets even though it activates
		// segwit at height 1 and does not currently emit mweb template fields.
		strcpy(params, "[{\"rules\":[\"segwit\",\"mweb\"]}]");
	}
	else if (is_progpow && !is_firopow) {
		sprintf(params, "[]");
	}
	else {
		strcpy(params, "[{}]");
	}

	if(!strcmp(coind->symbol, "PPC")) strcpy(params, "[]");
	else if(g_stratum_segwit && !is_firopow && !is_homescrypt) strcpy(params, "[{\"rules\":[\"segwit\"]}]");
       
	coind->usemweb |= g_stratum_mweb;

       if(coind->usemweb) 
       {
       strcpy(params, "[{\"rules\":[\"segwit\",\"mweb\"]}]");
       debuglog("%s mweb enabled\n", coind->symbol);
       } 

	// DigiByte: the algo is the second getblocktemplate argument
	if (!strcmp(g_stratum_algo, "odo")) {
		size_t n = strlen(params);
		const char *add = n == 2 ? "{},\"odo\"]" : ",\"odo\"]";
		if (n >= 2 && params[n - 1] == ']' && n - 1 + strlen(add) < sizeof(params))
			memcpy(params + n - 1, add, strlen(add) + 1);
	}

	json_value *json = rpc_call(&coind->rpc, "getblocktemplate", params, coind);
	if(!json || json_is_null(json))
	{
		// coind_error() reset auto_ready, and DCR gbt can fail
		if (strcmp(coind->rpcencoding, "DCR") == 0)
			debuglog("decred getblocktemplate failed\n");
		else
			coind_error(coind, "getblocktemplate");
		return NULL;
	}

	json_value *json_result = json_get_object(json, "result");
	if(!json_result || json_is_null(json_result))
	{
		coind_error(coind, "getblocktemplate result");
		json_value_free(json);
		return NULL;
	}

	// Verus: the miner pads the solution template and fills its last 15 bytes
	const char *verus_sol = NULL, *verus_nonce = NULL;
	if (is_verus)
	{
		const char *sol = verus_sol = json_get_string(json_result, "solution");
		const char *nonce = verus_nonce = json_get_string(json_result, "nonce");
		size_t sol_len = sol ? strlen(sol) : 0;
		// PBaaS (solution version > 6) blocks carry the node's header nonce
		bool pbaas = sol && strlen(sol) >= 8 && strtoul(std::string(sol, 2).c_str(), NULL, 16) > 6;
		if (!sol || sol_len < 16 || sol_len % 2 || sol_len > 2 * (1344 - 15) || !ishexa((char *) sol, sol_len) ||
			(nonce && (strlen(nonce) != 64 || !ishexa((char *) nonce, 64))) || (pbaas && !nonce))
		{
			coind_error(coind, "getblocktemplate solution");
			json_value_free(json);
			return NULL;
		}
	}

	// segwit rule
	json_value *json_rules = json_get_array(json_result, "rules");
	if(json_rules && !strlen(coind->witness_magic) && json_rules->u.array.length) {
		for (int i=0; i<json_rules->u.array.length; i++) {
			json_value *val = json_rules->u.array.values[i];
			if((!strcmp(val->u.string.ptr, "segwit")) || (coind->p2wpkh)) {
				const char *commitment = json_get_string(json_result, "default_witness_commitment");
				strcpy(coind->witness_magic, "aa21a9ed");
				if (commitment && strlen(commitment) > 12) {
					strncpy(coind->witness_magic, &commitment[4], 8);
					coind->witness_magic[8] = '\0';
				}
				coind->usesegwit |= coind->p2wpkh;
				coind->usesegwit |= g_stratum_segwit;
				
				if (coind->usesegwit)
					debuglog("%s segwit enabled, magic %s\n", coind->symbol, coind->witness_magic);

				break;
			}
		}
	}

	json_value *json_tx = json_get_array(json_result, "transactions");
	if(!json_tx)
	{
		coind_error(coind, "getblocktemplate transactions");
		json_value_free(json);
		return NULL;
	}

	json_value *json_coinbaseaux = json_get_object(json_result, "coinbaseaux");
	if(!json_coinbaseaux && coind->isaux)
	{
		coind_error(coind, "getblocktemplate coinbaseaux");
		json_value_free(json);
		return NULL;
	}

	json_value *json_blocksubsidy = NULL; json_value *json_blocksubsidy_result = NULL;
	if (strcmp(coind->rpcencoding, "ZEC") == 0) {
		json_blocksubsidy = rpc_call(&coind->rpc, "getblocksubsidy", "[]", coind);
		if(!json_blocksubsidy || json_is_null(json_blocksubsidy)) {
			coind_error(coind, "getblocksubsidy");
			return NULL;
		}

		json_blocksubsidy_result = json_get_object(json_blocksubsidy, "result");
		if(!json_blocksubsidy_result || json_is_null(json_blocksubsidy_result))
		{
			coind_error(coind, "getblocksubsidy result");
			json_value_free(json_blocksubsidy);
			return NULL;
		}

	}

	YAAMP_JOB_TEMPLATE *templ = new YAAMP_JOB_TEMPLATE();

	templ->created = time(NULL);
	if (verus_sol) STRSET(templ->verus_solution, verus_sol);
	if (verus_nonce) STRSET(templ->verus_nonce, verus_nonce);
	templ->value = json_get_int(json_result, "coinbasevalue");
	templ->height = json_get_int(json_result, "height");
	sprintf(templ->version, "%08x", (unsigned int)json_get_int(json_result, "version"));
	sprintf(templ->ntime, "%08x", (unsigned int)json_get_int(json_result, "curtime"));

	if (strcmp(coind->rpcencoding, "ZEC") == 0) {
		const double miner_reward = json_get_double(json_blocksubsidy_result, "miner");
		if (miner_reward != 0.) {
			templ->value = miner_reward * 100000000;
			coind->reward = miner_reward;
		}
	}

	json_value_free(json_blocksubsidy);

	const char *bits = str_fits(json_get_string(json_result, "bits"), sizeof(templ->nbits), "templ->nbits");
	strcpy(templ->nbits, bits ? bits : "");

	// Scash derives the RandomX key from ntime / rx_epoch_duration. Mainnet
	// uses one week; regtest and other forks may report a shorter period.
	templ->rx_epoch_duration = 604800;
	if (is_randomscash) {
		int rx_epoch_duration = json_get_int(json_result, "rx_epoch_duration");
		if (rx_epoch_duration > 0)
			templ->rx_epoch_duration = (uint64_t)rx_epoch_duration;
	}

	const char *prev = json_get_string(json_result, "previousblockhash");
	STRSET(templ->prevhash_hex, prev ? prev : "");
	const char *flags = json_get_string(json_coinbaseaux, "flags");
	STRSET(templ->flags, flags ? flags : "");
	strcpy(templ->priceinfo, "");

	//////////////////////////////////////////////////////////////////////////////////////////////////////////////////////////

	if (is_firopow) {
		templ->header_hash = uint256();
		const char *pprpcheader = json_get_string(json_result, "pprpcheader");
		templ->header_hash = uint256S(json_get_string(json_result, "pprpcheader"));
	}
	
	//////////////////////////////////////////////////////////////////////////////////////////////////////////////////////////
	
	// disable coin on next template on gbt-flag
	coind->mining_disabled = json_get_bool(json_result, "mining_disabled");

	if (coind->mining_disabled) {
		debuglog("mining disabled for next block on %s\n",coind->symbol);
	}

	// LTC mw-eb
	const char *mweb = json_get_string(json_result, "mweb");
	if (mweb && *mweb && !(templ->mweb = strdup(mweb)))
		str_fail("templ->mweb", strlen(mweb) + 1, 0);

	// LBC Claim Tree (with wallet gbt patch)
	const char *claim = json_get_string(json_result, "claimtrie");
	if (claim) {
		STRSET(templ->claim_hex, claim);
		// debuglog("claimtrie: %s\n", templ->claim_hex);
	}
	else if (strcmp(coind->symbol, "LBC") == 0) {
		json_value *json_claim = rpc_call(&coind->rpc, "getclaimtrie");
		if (!json_claim || json_claim->type != json_object)
			return NULL;
		json_value *json_cls = json_get_array(json_claim, "result");
		if (!json_cls || !json_is_array(json_cls))
			return NULL;
		// get first claim "", seems the root
		// if empty need 0000000000000000000000000000000000000000000000000000000000000001
		json_value *json_obj = json_cls->u.array.values[0];
		if (!json_obj || json_claim->type != json_object)
			return NULL;
		claim = json_get_string(json_obj, "hash");
		if (claim) {
			STRSET(templ->claim_hex, claim);
			debuglog("claim_hex: %s\n", templ->claim_hex);
		}
	}
	else if (strcmp(coind->symbol, "BITC") == 0) {
		if (strlen(json_get_string(json_result, "priceinfo")) < 1000) {
			templ->needpriceinfo = json_get_bool(json_result, "needpriceinfo");
            if (templ->needpriceinfo)
				STRSET(templ->priceinfo, json_get_string(json_result, "priceinfo"));
		}
	}

	const char *sc_root = json_get_string(json_result, "stateroot");
	const char *sc_utxo = json_get_string(json_result, "utxoroot");
	if (sc_root && sc_utxo) {
		// LUX Smart Contracts, 144-bytes block headers
		str_copy(&templ->extradata_hex[ 0], 64 + 1, sc_root, "stateroot"); // 32-bytes hash (64 in hexa)
		str_copy(&templ->extradata_hex[64], sizeof(templ->extradata_hex) - 64, sc_utxo, "utxoroot"); // 32-bytes hash too

		// same weird byte order as previousblockhash field
		ser_string_be2(sc_root, &templ->extradata_be[ 0], 8);
		ser_string_be2(sc_utxo, &templ->extradata_be[64], 8);
	}

	if (strcmp(coind->rpcencoding, "DCR") == 0) {
		decred_fix_template(coind, templ, json_result);
	}

	if (!templ->height || !templ->nbits || !strlen(templ->prevhash_hex)) {
		stratumlog("%s warning, gbt incorrect : version=%s height=%d value=%d bits=%s time=%s prev=%s\n",
			coind->symbol, templ->version, templ->height, templ->value, templ->nbits, templ->ntime, templ->prevhash_hex);
	}

	// temporary hack, until wallet is fixed...
	if (!strcmp(coind->symbol, "MBL")) { // MBL: chainid in version
		unsigned int nVersion = (unsigned int)json_get_int(json_result, "version");
		if ((nVersion & 0xFFFF0000UL) == 0) {
			nVersion |= (0x16UL << 16);
			debuglog("%s version %s >> %08x\n", coind->symbol, templ->version, nVersion);
		}
		sprintf(templ->version, "%08x", nVersion);
	}

//	debuglog("%s ntime %s\n", coind->symbol, templ->ntime);
//	uint64_t target = decode_compact(json_get_string(json_result, "bits"));
//	coind->difficulty = target_to_diff(target);

//	string_lower(templ->ntime);
//	string_lower(templ->nbits);

//	char target[1024];
//	strcpy(target, json_get_string(json_result, "target"));
//	uint64_t coin_target = decode_compact(templ->nbits);
//	debuglog("nbits %s\n", templ->nbits);
//	debuglog("target %s\n", target);
//	debuglog("0000%016llx\n", coin_target);

	if(coind->isaux)
	{
		json_value_free(json);
		coind_getauxblock(coind);
		return templ;
	}

	//////////////////////////////////////////////////////////////////////////////////////////

	vector<string> txhashes;
	vector<string> txids;
	txhashes.push_back("");
	txids.push_back("");

	templ->has_segwit_txs = false;

	templ->has_filtered_txs = false;
	templ->filtered_txs_fee = 0;

	for(int i = 0; i < json_tx->u.array.length; i++)
	{
		const char *p = json_get_string(json_tx->u.array.values[i], "hash");
		char hash_be[256] = { 0 };

		if (templ->has_filtered_txs) {
			templ->filtered_txs_fee += json_get_int(json_tx->u.array.values[i], "fee");
			continue;
		}

		string_be(str_fits(p, sizeof(hash_be), "tx hash"), hash_be);
		txhashes.push_back(hash_be);

		const char *txid = json_get_string(json_tx->u.array.values[i], "txid");
		if(txid && strlen(txid)) {
			char txid_be[256] = { 0 };
			string_be(str_fits(txid, sizeof(txid_be), "txid"), txid_be);
			txids.push_back(txid_be);
			if (strcmp(hash_be, txid_be)) {
				templ->has_segwit_txs = true; // if not, its useless to generate a segwit block, bigger
			}
		} else {
			templ->has_segwit_txs = false; // force disable if not supported (no txid fields)
		}

		const char *d = json_get_string(json_tx->u.array.values[i], "data");
		templ->txdata.push_back(d);

		// if wanted, we can limit the count of txs to include
		// EmberPow uses the node's witness commitment for the complete template.
		if (!is_emberpow && g_limit_txs_per_block && i >= g_limit_txs_per_block-2) {
			debuglog("limiting block to %d first txs (of %d)\n", g_limit_txs_per_block, json_tx->u.array.length);
			templ->has_filtered_txs = true;
		}
	}

	if (templ->mweb) templ->has_segwit_txs = true;

	if (templ->has_filtered_txs) {
		// coinbasevalue is a total with all tx fees, need to reduce it if some are skipped
		templ->value -= templ->filtered_txs_fee;
	}

	templ->txmerkles[0] = '\0';
	if(templ->has_segwit_txs) {
		templ->txcount = txids.size();
		templ->txsteps = merkle_steps(txids);
	} else {
		templ->txcount = txhashes.size();
		templ->txsteps = merkle_steps(txhashes);
	}

	// to fix:  filtered_txs can not be used with segwit coins as filtering txs from template corrupts
	//			the witness hash tree in given witness commitment by gbt
	templ->has_segwit_txs |= coind->p2wpkh;
	const char *default_commitment = json_get_string(json_result, "default_witness_commitment");
	if (default_commitment && strlen(default_commitment) > 0) {
		// Segwit is active (GBT provides commitment). Include the commitment
		// and serialize the coinbase as witness even when the template has no
		// segwit txs (e.g. empty-mempool blocks).
		templ->has_segwit_txs = true;
	}
	if(templ->has_segwit_txs) {
		// * We compute the witness hash (which is the hash including witnesses) of all the block's transactions, except the
		//   coinbase (where 0x0000....0000 is used instead).
		// * The coinbase scriptWitness is a stack of a single 32-byte vector, containing a witness nonce (unconstrained).
		// * We build a merkle tree with all those witness hashes as leaves (similar to the hashMerkleRoot in the block header).
		// * There must be at least one output whose scriptPubKey is a single 36-byte push, the first 4 bytes (magic) of which are
		//   {0xaa, 0x21, 0xa9, 0xed}, and the following 32 bytes are SHA256^2(witness root, witness nonce). In case there are
		/*
		char bin[YAAMP_HASHLEN_BIN*2];
		char witness[128] = { 0 };
		vector<string> mt_verify = merkle_steps(txhashes);
		string witness_mt = merkle_with_first(mt_verify, "0000000000000000000000000000000000000000000000000000000000000000");
		mt_verify.clear();
		witness_mt = witness_mt + "0000000000000000000000000000000000000000000000000000000000000000";

		binlify((unsigned char *)bin, witness_mt.c_str());
		sha256_double_hash_hex(bin, witness, YAAMP_HASHLEN_BIN*2);

		int clen = (int) (strlen(coind->witness_magic) + strlen(witness)); // 4 + 32 = 36 = 0x24
		sprintf(coind->commitment, "6a%02x%s%s", clen/2, coind->witness_magic, witness);
		*/
		// default commitment is already computed correctly
		if (default_commitment) {
			STRSET(coind->commitment, default_commitment);
		} else if (is_emberpow) {
			coind_error(coind, "getblocktemplate witness commitment");
			json_value_free(json);
			delete templ;
			return NULL;
		} else {
			templ->has_segwit_txs = false;
		}
	}

	txhashes.clear();
	txids.clear();

	vector<string>::const_iterator i;
	for(i = templ->txsteps.begin(); i != templ->txsteps.end(); ++i)
		STRADDF(templ->txmerkles, "\"%s\",", (*i).c_str());

	if(templ->txmerkles[0])
		templ->txmerkles[strlen(templ->txmerkles)-1] = 0;

//	debuglog("merkle transactions %d [%s]\n", templ->txcount, templ->txmerkles);
	ser_string_be2(templ->prevhash_hex, templ->prevhash_be, 8);

	if(!strcmp(coind->symbol, "LBC"))
		ser_string_be2(templ->claim_hex, templ->claim_be, 8);

	if(!coind->pos)
		coind_aux_build_auxs(templ);

	coinbase_create(coind, templ, json_result);
	json_value_free(json);


	// create coinbase-string and merkleroot-string
	int coinbase_len = strlen(templ->coinbase);
	if (coinbase_len == 0) {
		STRFMT(templ->coinbase, "%s%s%s", templ->coinb1,
			(is_equihash || is_emberpow) ? "" : "0000000000000000", templ->coinb2);
		coinbase_len = strlen(templ->coinbase);
	}

	unsigned char coinbase_bin[sizeof(templ->coinbase)/2];
	memset(coinbase_bin, 0, sizeof(coinbase_bin));
	binlify(coinbase_bin, templ->coinbase);

	char doublehash[128]; memset(doublehash, 0, 128);

	YAAMP_HASH_FUNCTION merkle_hash = sha256_double_hash_hex;
//		if (g_current_algo->merkle_func)
//			merkle_hash = g_current_algo->merkle_func;
	merkle_hash((char *)coinbase_bin, doublehash, coinbase_len/2);

	string merkleroot = merkle_with_first(templ->txsteps, doublehash);
	strcpy(templ->merkleroot, merkleroot.c_str());

	if (is_emberpow)
	{
		// A job keeps its epoch context across new templates and epoch changes.
		templ->emberpow_context = emberpow::context_for_height(templ->height);
		if (!templ->emberpow_context) {
			coind_error(coind, "EmberPow epoch context");
			delete templ;
			return NULL;
		}
		templ->header_seed = uint256S(to_hex(emberpow::seed(templ->height)));
		templ->header_hash = build_header_hash(templ);
	}
	else if (is_meraki)
	{
		// Telestai's Meraki fork uses a fixed 27500-block epoch and its own
		// KISS99 seed constant, so it must not share the Kawpow context.
		meraki_update_epoch(coind->id, templ->height);
		templ->header_seed = meraki_epoch_seed(templ->height);
		templ->header_hash = build_header_hash(templ);
	}
	else if (is_progpow && !is_meraki)
	{
		update_epoch(coind->id, templ->height);
		templ->header_seed = get_kawpow_seed(templ->height);
		if (!is_firopow)
		{
			templ->header_hash = build_header_hash(templ);
		}
	}

	return templ;
}

////////////////////////////////////////////////////////////////////////////////////////////////////////////

bool coind_create_job(YAAMP_COIND *coind, bool force)
{
//	debuglog("create job %s\n", coind->symbol);

	bool b = rpc_connected(&coind->rpc);
	if(!b) return false;

	CommonLock(&coind->mutex);

	YAAMP_JOB_TEMPLATE *templ;

	// DCR gbt block header is not compatible with getwork submit, so...
	str_overflows = 0;

	if (coind->usegetwork && strcmp(coind->rpcencoding, "DCR") == 0)
		templ = decred_create_worktemplate(coind);
	else
		templ = coind_create_template(coind);
	templ = coind_drop_overflowed(coind, templ);

	if(!templ)
	{
		CommonUnlock(&coind->mutex);
//		debuglog("%s: create job template failed!\n", coind->symbol);
		return false;
	}

	YAAMP_JOB *job_last = coind->job;

	bool same_eth_work = job_last && job_last->templ &&
		!strcmp(templ->eth_header, job_last->templ->eth_header);
	// NEB refreshes a job every 30 s on the same parent by advancing
	// time_start; that must become a new notify, not be treated as a
	// duplicate template.
	bool same_neb_work = job_last && job_last->templ &&
		templ->neb_node_id == job_last->templ->neb_node_id &&
		templ->neb_time_start == job_last->templ->neb_time_start;

	if(	!force && job_last && job_last->templ && job_last->templ->created + 45 > time(NULL) &&
		(is_eth ? same_eth_work :
		(is_sha256dv ? job_last->templ->veil_header[0] && !strcmp(templ->veil_header, job_last->templ->veil_header) :
		(is_nebhash ? same_neb_work :
		(templ->height == job_last->templ->height &&
		templ->txcount == job_last->templ->txcount &&
		strcmp(templ->coinb2, job_last->templ->coinb2) == 0)))))
	{
//		debuglog("coind_create_job %s %d same template %x \n", coind->name, coind->height, coind->job->id);
		for(int i=0; i<templ->auxs_size; i++) {
			if (templ->auxs[i]) {
				free(templ->auxs[i]); templ->auxs[i] = NULL;
			}
		}

		if (templ->txcount) {
			templ->txsteps.clear();
			templ->txdata.clear();
		}
		delete templ;

		CommonUnlock(&coind->mutex);
		return true;
	}

	////////////////////////////////////////////////////////////////////////////////////////

	int height = coind->height;
	// Zano: the job template is the block being mined, so the coin height
	// tracks the template height directly (no +1 offset bookkeeping).
	if (is_zano)
		coind->height = templ->height;
	else
		coind->height = templ->height-1;

	if(height > coind->height)
	{
		stratumlog("%s went from %d to %d\n", coind->name, height, coind->height);
	//	coind->auto_ready = false;
	}

	if(height < coind->height && !coind->newblock)
	{
		if(coind->auto_ready && coind->notreportingcounter++ > 5)
			stratumlog("%s %d not reporting\n", coind->name, coind->height);
	}

	if (is_eth)
	{
		uint8_t target_be[32];
		if (ethash_parse_hex_target(templ->eth_target, target_be))
			ethash_target_to_diff(target_be, &coind->difficulty);
	}
	else if (is_zano)
	{
		// Zano getblocktemplate reports the network difficulty as a decimal
		// string; there is no compact "bits" field. Convert to the difficulty
		// scale used by the miner's share target.
		coind->difficulty = templ->eth_target[0] ? strtod(templ->eth_target, NULL) : 1.0;
	}
	else if (is_nebhash)
	{
		// NEB's target is an exact 256-bit little-endian value from the work
		// service; the Bitcoin compact-target calculation below is invalid.
		coind->difficulty = nebhash_target_hex_to_diff(templ->neb_target);
	}
	else if (is_meraki)
	{
		uint256 coin_target;
		decode_nbits(coin_target, (uint32_t)strtoul(templ->nbits, NULL, 16));
		coind->difficulty = meraki_target_to_diff(coin_target);
	}
	else
	{
		uint64_t coin_target = decode_compact(templ->nbits, (is_equihash)? 19 : 25);

		if (templ->nbits && !coin_target) coin_target = 0xFFFF000000000000ULL; // under decode_compact min diff
		coind->difficulty = target_to_diff_coin(coin_target, coind->powlimit_bits - ((is_equihash)? 0 : 16));
	}

//	stratumlog("%s %d diff %g %llx %s\n", coind->name, height, coind->difficulty, coin_target, templ->nbits);

	coind->newblock = false;

	////////////////////////////////////////////////////////////////////////////////////////

	if (job_last && job_last->templ && (templ->height == job_last->templ->height)) {
		if (coind->job) coind->job->status = JOB_STATUS_WAITING;
	}
	else if ((is_evrprogpow || is_meraki || is_zano) && coind->job) {
		// EvrProgpow miners are slow GPUs; at IBD block rates the previous job
		// can be replaced well before a share is found. Keep it in the job
		// list (as WAITING) so late shares still validate against its template.
		// job_check_status() prunes these after EVR_JOB_KEEPAGE seconds.
		coind->job->status = JOB_STATUS_WAITING;
	}
	else {
		object_delete(coind->job);
	}

	coind->job = new YAAMP_JOB();

	coind->job->status = JOB_STATUS_ACTIVE;
	coind->job->jobage = time(NULL);
	coind->job->deleted_at = 0;

	sprintf(coind->job->name, "%s", coind->symbol);

	coind->job->id = job_get_jobid();
	coind->job->templ = templ;

	coind->job->profit = coind_profitability(coind);
//	coind->job->maxspeed = coind_nethash(coind) *
//		(g_current_algo->profit? min(1.0, coind_profitability(coind)/g_current_algo->profit): 1);
	coind->job->maxspeed = coind_nethash(coind);

	coind->job->coind = coind;
	coind->job->remote = NULL;

	g_list_job.AddTail(coind->job);
	CommonUnlock(&coind->mutex);

//	debuglog("coind_create_job %s %d new job %x\n", coind->name, coind->height, coind->job->id);

	return true;
}
