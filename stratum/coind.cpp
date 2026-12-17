
#include <ctype.h>

#include "stratum.h"

void coind_error(YAAMP_COIND *coind, const char *s)
{
	coind->auto_ready = false;

	object_delete(coind);
	debuglog("%s error %s\n", coind->name, s);
}

double coind_profitability(YAAMP_COIND *coind)
{
	if(!coind->difficulty) return 0;
	if(coind->pool_ttf > g_stratum_max_ttf) return 0;

//	double prof = 24*60*60*1000 / (coind->difficulty / 1000000 * 0x100000000) * reward * coind->price;
//	double prof = 24*60*60*1000 / coind->difficulty / 4294.967296 * reward * coind->price;

	double prof = 20116.56761169 / coind->difficulty * coind->reward * coind->price;
	if(!strcmp(g_current_algo->name, "sha256")) prof *= 1000;

	if(!coind->isaux && !coind->pos)
	{
		for(CLI li = g_list_coind.first; li; li = li->next)
		{
			YAAMP_COIND *aux = (YAAMP_COIND *)li->data;
			if(!coind_can_mine(aux, true)) continue;

			prof += coind_profitability(aux);
		}
	}

	return prof;
}

double coind_nethash(YAAMP_COIND *coind)
{
	// Prefer the RPC-derived value stored by CoinService::updateCoinStats().
	// Fall back to the legacy difficulty estimate if the job has not run yet.
	if (coind->network_hash > 0) return coind->network_hash;

	int blocktime = (coind->blocktime)? coind->blocktime : std::max(std::min(coind->actual_ttf, 60), 30);
	if (is_zano) return coind->difficulty / blocktime;
	int powlimit_bits = 32;

	if (coind->powlimit_bits) powlimit_bits = coind->powlimit_bits;
	else {
		if (g_current_algo->powlimit_bits) powlimit_bits = g_current_algo->powlimit_bits;
	}

	double speed = coind->difficulty * pow(2, powlimit_bits)/ blocktime;

//	if(!strcmp(g_current_algo->name, "sha256")) speed *= 1000;

	return speed;
}

void coind_sort()
{
	for(CLI li = g_list_coind.first; li && li->next; li = li->next)
	{
		YAAMP_COIND *coind1 = (YAAMP_COIND *)li->data;
		if(coind1->deleted) continue;

		YAAMP_COIND *coind2 = (YAAMP_COIND *)li->next->data;
		if(coind2->deleted) continue;

		double p1 = coind_profitability(coind1);
		double p2 = coind_profitability(coind2);

		if(p2 > p1)
		{
			g_list_coind.Swap(li, li->next);
			coind_sort();

			return;
		}
	}
}

bool coind_can_mine(YAAMP_COIND *coind, bool isaux)
{
	if(coind->deleted) return false;
	if(!coind->enable) return false;
	if(!coind->auto_ready) return false;
	if(!rpc_connected(&coind->rpc)) return false;
	// NEB height/difficulty come from getinfo and the work-service job after
	// startup; the work-service template itself is the readiness signal.
	if (!is_nebhash)
	{
		if(!coind->height) return false;
		if(!coind->difficulty) return false;
	}
	if(coind->isaux != isaux) return false;
//	if(isaux && !coind->aux.chainid) return false;

	return true;
}

///////////////////////////////////////////////////////////////////////////////

// GETH-family daemons (ethash, xhash, ...) have no validateaddress RPC. Match
// the web backend's rule: EVM addresses are 0x (or 0X) plus 40 hex digits.
bool geth_valid_address(const char *address)
{
	if (!address) return false;
	if (strlen(address) != 42) return false;
	if (address[0] != '0' || (address[1] != 'x' && address[1] != 'X')) return false;
	for (int i = 2; i < 42; i++)
		if (!isxdigit((unsigned char)address[i])) return false;
	return true;
}

bool coind_validate_user_address(YAAMP_COIND *coind, char* const address)
{
	if(!address[0]) return false;

	// NEB nodes have no usable validateaddress RPC; verify bech32m locally.
	if (is_nebhash)
	{
		bool valid = nebhash_valid_address(address);
		if (!valid)
			stratumlog("%s: %s user address %s is not valid.\n", g_stratum_algo, coind->symbol, address);
		return valid;
	}

	// GETH/Parallax nodes do not implement validateaddress; validate locally.
	if (!strcasecmp(coind->rpcencoding, "GETH") || !strcasecmp(coind->rpcencoding, "NIRO"))
	{
		bool valid = geth_valid_address(address);
		if (!valid)
			stratumlog("%s: %s user address %s is not valid.\n", g_stratum_algo, coind->symbol, address);
		return valid;
	}

	char params[YAAMP_SMALLBUFSIZE];
	sprintf(params, "[\"%s\"]", address);

	json_value *json = rpc_call(&coind->rpc, "validateaddress", params);
	if(!json) return false;

	json_value *json_result = json_get_object(json, "result");
	if(!json_result) {
		json_value_free(json);
		return false;
	}

	bool isvalid = json_get_bool(json_result, "isvalid");
	if(!isvalid) stratumlog("%s: %s user address %s is not valid.\n", g_stratum_algo, coind->symbol, address);

	json_value_free(json);

	return isvalid;
}

///////////////////////////////////////////////////////////////////////////////

bool coind_validate_address(YAAMP_COIND *coind)
{
	if(!coind->wallet[0]) return false;

	char params[YAAMP_SMALLBUFSIZE];
	sprintf(params, "[\"%s\"]", coind->wallet);

	json_value *json;
	bool getaddressinfo = false;
	json = rpc_call(&coind->rpc, "validateaddress", params);
	if(!json) return false;

	json_value *json_result = json_get_object(json, "result");
	if (is_emberpow) {
		// Nember's validateaddress supplies the exact script for spendable
		// addresses. Never build a reward from a stale or partial payload.
		coind->script_pubkey[0] = '\0';
		bool owned = json_result && json_result->type == json_object &&
			json_get_bool(json_result, "isvalid") && json_get_bool(json_result, "ismine");
		json_value *script = owned ? json_get_object(json_result, "scriptPubKey") : nullptr;
		const char *hex = script && script->type == json_string ? script->u.string.ptr : nullptr;
		bool valid = hex && strlen(hex) == 50 && !strncmp(hex, "76a914", 6) &&
			!strcmp(hex + 46, "88ac") && base58_decode(coind->wallet, coind->script_pubkey) &&
			!strncmp(hex + 6, coind->script_pubkey, 40);
		if (!valid) coind->script_pubkey[0] = '\0';
		json_value_free(json);
		return valid;
	}
	if(!json_result)
	{
		json_value_free(json);
		return false;
	}

	if(!json_get_bool(json_result, "ismine"))
	{
		stratumlog("%s wallet is using getaddressinfo.\n", coind->name);
		getaddressinfo = true;
		json = rpc_call(&coind->rpc, "getaddressinfo", params);

		json_result = json_get_object(json, "result");
		if(!json_result)
		{
			json_value_free(json);
			return false;
		}
	}
	
	bool isvalid = getaddressinfo || json_get_bool(json_result, "isvalid");
	if(!isvalid) stratumlog("%s wallet %s is not valid.\n", coind->name, coind->wallet);

	bool ismine = json_get_bool(json_result, "ismine");
	if(!ismine) stratumlog("%s wallet %s is not mine.\n", coind->name, coind->wallet);
	else isvalid = ismine;

	const char *p = json_get_string(json_result, "pubkey");
	strcpy(coind->pubkey, p ? p : "");

	const char *acc = json_get_string(json_result, "account");
	if (acc) strcpy(coind->account, acc);

	// Bech32 wallets cannot be base58-decoded; the scriptPubKey fallback below
	// handles them, so only warn if that fallback also fails.
	bool decoded_script = base58_decode(coind->wallet, coind->script_pubkey);

	coind->p2sh_address = json_get_bool(json_result, "isscript");
	coind->p2wpkh =  json_get_bool(json_result, "iswitness");

	// if base58 decode fails
	if (!strlen(coind->script_pubkey)) {
		const char *pk = json_get_string(json_result, "scriptPubKey");
		if (pk && coind->p2wpkh ) {
			strcpy(coind->script_pubkey, pk);
		}
		else if (pk && strlen(pk) > 10) {
			strcpy(coind->script_pubkey, &pk[6]);
			coind->script_pubkey[strlen(pk)-6-4] = '\0';
			stratumlog("%s %s extracted script pubkey is %s\n", coind->symbol, coind->wallet, coind->script_pubkey);
		} else {
			stratumlog("%s wallet addr '%s' seems incorrect!'", coind->symbol, coind->wallet);
		}
	}
	if (!decoded_script && !strlen(coind->script_pubkey))
		stratumlog("Warning: unable to decode %s %s script pubkey\n", coind->symbol, coind->wallet);
	json_value_free(json);

	return isvalid && ismine;
}

void coind_init(YAAMP_COIND *coind)
{
	char params[YAAMP_SMALLBUFSIZE];
	char account[YAAMP_SMALLBUFSIZE];

	yaamp_create_mutex(&coind->mutex);

	// Ethereum and NEB nodes have none of the wallet RPCs below: work and
	// height come from eth_getWork/eth_blockNumber (or the NEB work service),
	// and the pool beneficiary is configured directly on the node.
	if (is_eth || is_nebhash || is_zano)
		return;

	strcpy(account, coind->account);
	if(!strcmp(coind->rpcencoding, "DCR")) {
		coind->usegetwork = true;
		//sprintf(account, "default");
	}

	bool valid = coind_validate_address(coind);
	if(valid) return;

	if (is_emberpow) {
		// Nember's getrawchangeaddress takes no address-type argument.
		// Keep an explicitly configured recipient; an invalid one requires
		// operator review instead of silently replacing the reward address.
		if (coind->wallet[0]) {
			coind->script_pubkey[0] = '\0';
			stratumlog("NEMB configured pool reward address is not owned by this wallet; mining paused.\n");
			return;
		}
		json_value *reply = rpc_call(&coind->rpc, "getrawchangeaddress", "[]");
		json_value *result = json_get_object(reply, "result");
		json_value *error = json_get_object(reply, "error");
		if (result && result->type == json_string && (!error || error->type == json_null))
			STRSET(coind->wallet, result->u.string.ptr);
		if (reply) json_value_free(reply);
		if (!coind_validate_address(coind)) {
			coind->wallet[0] = coind->script_pubkey[0] = '\0';
			stratumlog("NEMB pool reward address unavailable; configure an owned master_wallet before mining.\n");
		}
		return;
	}

	snprintf(params, sizeof(params), "[\"legacy\"]");

	// the wallet answers are copied with STRSET: an oversized one leaves the
	// wallet empty instead of overflowing it
	json_value *json = rpc_call(&coind->rpc, "getrawchangeaddress", params);
	if (json && json->u.object.length && json->u.object.values[0].value->type == json_string) {
		STRSET(coind->wallet, json->u.object.values[0].value->u.string.ptr);
	}
	if (!valid) {
		if (json) json_value_free(json);
		json = rpc_call(&coind->rpc, "getaddressesbyaccount", params);

		if (json && json_is_array(json) && json->u.object.length) {
			debuglog("is array...\n");
			if (json->u.object.values[0].value->type == json_string)
				STRSET(coind->wallet, json->u.object.values[0].value->u.string.ptr);
		}
	}
	if (!valid) {
		if (json) json_value_free(json);
		json = rpc_call(&coind->rpc, "getaddressesbylabel", params);
		if (json && json->u.object.length >= 2 && !strcmp(json->u.object.values[0].name, "result")
			&& !strcmp(json->u.object.values[1].name, "error"))
		{
			json_value *result = json->u.object.values[0].value;
			json_value *error = json->u.object.values[1].value;
			if (error->type != json_object) {
				//{"result":{"SeaVFG3CRtSSP97BE5mhJA33EGtT1MkCj9":{"purpose":"receive"}},"error":null,"id":"3"}
				if (result->type == json_object && result->u.object.length)
					STRSET(coind->wallet, result->u.object.values[0].name);
			}
			else if (error->u.object.length && error->u.object.values[0].value->type == json_integer
				&& error->u.object.values[0].value->u.integer == -18) {
				//{"result":null,"error":{"code":-18,"message":"No wallet is loaded. ..."},"id":"3"}
				debuglog("NOTICE -- coind_init -- %s says there's no wallet (code -18), creating\n", coind->symbol);
				json_value_free(json);
				json = rpc_call(&coind->rpc, "createwallet", params);
				if (json) json_value_free(json);
				json = rpc_call(&coind->rpc, "getnewaddress", params);
				if (json && json->u.object.length && json->u.object.values[0].value->type == json_string) {
					STRSET(coind->wallet, json->u.object.values[0].value->u.string.ptr);
				}
			}
		}
	}

	if (json) json_value_free(json);

	coind_validate_address(coind);
	if (strlen(coind->wallet)) {
		debuglog(">>>>>>>>>>>>>>>>>>>> using wallet %s %s\n",
			coind->wallet, coind->account);
	}
}

///////////////////////////////////////////////////////////////////////////////

//void coind_signal(YAAMP_COIND *coind)
//{
//	debuglog("coind_signal %s\n", coind->symbol);
//	CommonLock(&coind->mutex);
//	pthread_cond_signal(&coind->cond);
//	CommonUnlock(&coind->mutex);
//}

void coind_terminate(YAAMP_COIND *coind)
{
	debuglog("disconnecting from coind %s\n", coind->symbol);

	rpc_close(&coind->rpc);
#ifdef HAVE_CURL
	if (coind->rpc.curl) rpc_curl_close(&coind->rpc);
#endif

	pthread_mutex_unlock(&coind->mutex);
	pthread_mutex_destroy(&coind->mutex);
//	pthread_cond_destroy(&coind->cond);

	object_delete(coind);

//	pthread_exit(NULL);
}

//void *coind_thread(void *p)
//{
//	YAAMP_COIND *coind = (YAAMP_COIND *)p;
//	debuglog("connecting to coind %s\n", coind->symbol);

//	bool b = rpc_connect(&coind->rpc);
//	if(!b) coind_terminate(coind);

//	coind_init(coind);

//	CommonLock(&coind->mutex);
//	while(!coind->deleted)
//	{
//		job_create_last(coind, true);
//		pthread_cond_wait(&coind->cond, &coind->mutex);
//	}

//	coind_terminate(coind);
//}






