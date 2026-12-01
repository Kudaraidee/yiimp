#include "stratum.h"
#include "work.h"
#include "json.h"

#include <algos/progpow/zano/hash.h>

bool zano_build_template(YAAMP_COIND *coind, YAAMP_JOB_TEMPLATE *templ)
{
	if (!coind || !templ)
		return false;

	char params[1024];
	memset(params, 0, sizeof(params));
	STRFMT(params, "[{\"wallet_address\":\"%s\",\"pos_block\":false}]", coind->wallet);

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
	const char *target = json_get_string(res, "difficulty");

	if (header_hash)
		templ->header_hash = uint256S(std::string(header_hash));
	if (seed)
		snprintf(templ->eth_seed, sizeof(templ->eth_seed), "0x%s", seed);
	if (target)
		snprintf(templ->eth_target, sizeof(templ->eth_target), "0x%s", target);

	templ->txcount = 0;
	templ->created = time(NULL);

	json_value_free(json);
	return true;
}
