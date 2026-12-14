// ProgPoWZ reference hashes from Miningcore f229551a1c32f44fba10f403c411811c8cb8752f.
// Exercise pool integration, work selection, wire targets and Zano block RPCs.
#include "../stratum.h"
#include "protocol/zano/work.h"
#include "algos/progpow/zano/hash.h"

#include <cmath>
#include <fstream>
#include <sstream>

extern json_value *(*g_rpc_mock_handler)(const char *, const char *);

namespace {
int failures = 0;
string template_json, submitted_blob;
string submit_status = "OK";
uint64_t header_nonce = 0x0123456789abcdefULL;
const string header_hash = "030a11181f262d343b424950575e656c737a81888f969da4abb2b9c0c7ced5dc";
const string parent(64, '0');
const string block_id(64, 'a');
const string mix_zero = "1b26c796781dc9787593c8f2159205c7b00077de4fe04716825b50aa73422d00";

void check(bool ok, const char *label)
{
	if (!ok) { fprintf(stderr, "FAIL %s\n", label); failures++; }
}

json_value *parse(const string& text) { return json_parse(text.c_str(), text.size()); }

json_value *mock_rpc(const char *method, const char *params)
{
	if (!strcmp(method, "getblocktemplate")) return parse(template_json);
	if (!strcmp(method, "submitblock"))
	{
		json_value *p = parse(params);
		check(p && p->type == json_array && p->u.array.length == 1, "submitblock array params");
		if (p && p->type == json_array && p->u.array.length == 1)
			submitted_blob = p->u.array.values[0]->u.string.ptr;
		if (p) json_value_free(p);
		return parse("{\"result\":{\"status\":\"" + submit_status + "\"}}");
	}
	if (!strcmp(method, "getblockheaderbyheight"))
		return parse("{\"result\":{\"status\":\"OK\",\"block_header\":{\"height\":1,\"nonce\":" +
			std::to_string(header_nonce) + ",\"hash\":\"" + block_id + "\",\"prev_hash\":\"" + parent + "\"}}}");
	check(false, "only Zano RPC methods used");
	return NULL;
}

void test_hashes(const char *path)
{
	std::ifstream f(path);
	check(f.good(), "reference vectors opened");
	string line;
	int count = 0, coinid = 991;
	while (std::getline(f, line))
	{
		if (line.empty() || line[0] == '#') continue;
		int height;
		string nonce, mix, final, actual_mix;
		std::istringstream row(line);
		check(bool(row >> height >> nonce >> mix >> final), "reference vector parsed");
		zano_update_epoch(coinid, height);
		uint256 actual = zano_hash(header_hash, nonce, actual_mix, coinid, height);
		check(actual_mix == mix && actual.ToString() == final, "Miningcore mix and final hash");
		count++;
	}
	check(count == 18, "all 18 reference cases covered");
	// Verify late work after the cached context has advanced into epoch 1.
	string mix;
	check(zano_hash(header_hash, "0000000000000000", mix, coinid, 49).ToString() ==
		"ce7c57c87d393332e6c7fbf513df16ee837a4c7382ec3fea18829035043d6c70",
		"late share uses original job epoch and height");
}

void test_targets()
{
	arith_uint256 max;
	max.SetHex(string(64, 'f'));
	check(UintToArith256(zano_diff_to_target(1)) == max, "difficulty 1 target");
	check(UintToArith256(zano_diff_to_target(2)) == max / arith_uint256(2), "difficulty 2 target");
	check(UintToArith256(zano_diff_to_target(1.5)) == (max / arith_uint256(3)) * arith_uint256(2),
		"fractional difficulty target");
	check(UintToArith256(zano_diff_to_target(0.5)) == max, "sub-unit target saturates");
	check(zano_diff_to_target(0).IsNull() && zano_diff_to_target(INFINITY).IsNull(), "invalid target inputs");
}

void test_initial_difficulty()
{
	const double saved_min = g_stratum_min_diff, saved_max = g_stratum_max_diff;
	const bool saved_static = g_stratum_allow_static_diff;
	g_stratum_min_diff = 10000000;
	g_stratum_max_diff = 1000000000000.0;
	g_stratum_allow_static_diff = true;
	YAAMP_CLIENT client{};
	for (const auto& item : std::vector<std::pair<string, double>>{
		{"d=1", 10000000}, {"sd=1", 10000000},
		{"d=100000000", 100000000}, {"sd=100000000.5", 100000000.5},
		{"d=10000000000000", 1000000000000.0}})
	{
		strcpy(client.password, item.first.c_str());
		client_initialize_difficulty(&client);
		check(client.difficulty_actual == item.second, "Zano initial difficulty respects configured bounds");
		check(client.share_target == zano_diff_to_target(item.second), "Zano initial wire target matches bounded difficulty");
		check(client.difficulty_fixed == (item.first.substr(0, 2) == "d="), "Zano d pins but sd permits vardiff");
	}
	g_stratum_min_diff = saved_min;
	g_stratum_max_diff = saved_max;
	g_stratum_allow_static_diff = saved_static;
}

void test_work_and_submit()
{
	g_rpc_mock_handler = mock_rpc;
	auto *coin = new YAAMP_COIND();
	yaamp_create_mutex(&coin->mutex);
	coin->id = 992;
	coin->enable = coin->auto_ready = true;
	coin->height = 1;
	coin->difficulty = 1000000;
	strcpy(coin->symbol, "ZANO");
	auto *templ = new YAAMP_JOB_TEMPLATE();
	const string blob = "010000000000000000" + string(20000, 'a');
	template_json = "{\"result\":{\"status\":\"OK\",\"height\":1,\"header_hash\":\"" + header_hash +
		"\",\"seed\":\"" + parent + "\",\"prev_hash\":\"" + parent +
		"\",\"difficulty\":\"1000000\",\"blocktemplate_blob\":\"" + blob + "\"}}";
	check(zano_build_template(coin, templ), "large template accepted");
	check(templ->zano_blob == blob && templ->coinb1[0] == 0, "full blob retained beyond coinbase limit");
	check(zano_get_coin_context(coin->id) != NULL, "template initializes epoch context");

	string block;
	check(zano_build_block_blob(blob, header_nonce, block), "block built");
	check(block.substr(0, 18) == "01efcdab8967452301" && block.substr(18) == blob.substr(18),
		"only eight little-endian nonce bytes replaced");
	check(!zano_build_block_blob("0100", 1, block) && !zano_build_block_blob(string(18, 'z'), 1, block),
		"malformed block refused");
	char hash[65];
	check(zano_submit_block(coin, templ, header_nonce, hash, sizeof(hash)), "submitblock status OK");
	check(submitted_blob.substr(0, 18) == "01efcdab8967452301" && hash == block_id, "canonical block id recorded");
	uint64_t nonce = header_nonce;
	header_nonce++;
	check(zano_submit_block(coin, templ, nonce, hash, sizeof(hash)) && !hash[0], "different canonical nonce not credited");
	header_nonce = nonce;
	submit_status = "REJECTED";
	check(!zano_submit_block(coin, templ, nonce, hash, sizeof(hash)), "node rejection preserved");
	submit_status = "OK";

	auto *old = new YAAMP_JOB();
	old->coind = coin;
	old->status = JOB_STATUS_WAITING;
	g_list_job.AddTail(old);
	auto *job = new YAAMP_JOB();
	job->id = 901;
	job->coind = coin;
	job->templ = templ;
	job->status = JOB_STATUS_ACTIVE;
	g_list_job.AddTail(job);
	auto *client = new YAAMP_CLIENT();
	client->coinid = coin->id;
	client->difficulty_actual = 2;
	client->share_target = zano_diff_to_target(2);
	client->is_ethproxy = true;
	strcpy(client->username, "test");
	strcpy(client->extranonce1, "000001");
	g_list_client.AddTail(client);
	check(job_get_last_for_ethash(client) == job, "work search skips oldest waiting job");
	g_autoexchange = true;
	client->coins_mining_list.push_back("ZANO");
	check(job_get_last_for_ethash(client) == job, "explicit coin work search finds newest job");
	g_autoexchange = false;
	char buffer[1024];
	zano_job_mining_notify_buffer(job, client, buffer);
	json_value *push = parse(buffer);
	json_value *work = push ? json_get_object(push, "result") : NULL;
	check(work && work->type == json_array && work->u.array.length == 4 &&
		string(work->u.array.values[2]->u.string.ptr) == "0x" + client->share_target.ToString() &&
		string(work->u.array.values[3]->u.string.ptr) == "0x0000000000000001", "ethproxy push uses worker target and height");
	if (push) json_value_free(push);

	int sockets[2];
	check(!socketpair(AF_UNIX, SOCK_STREAM, 0, sockets), "protocol socket pair");
	YAAMP_SOCKET sock{};
	sock.sock = sockets[0];
	client->sock = &sock;
	auto response = [&]() {
		char wire[2048] = {};
		int n = recv(sockets[1], wire, sizeof(wire) - 1, MSG_DONTWAIT);
		check(n > 0, "protocol reply received");
		return n > 0 ? parse(string(wire, n)) : nullptr;
	};
	client->id_int = 7;
	client_send_result(client, "true");
	json_value *reply = response();
	check(reply && json_get_int(reply, "id") == 7 &&
		string(json_get_string(reply, "jsonrpc") ?: "") == "2.0", "ethproxy numeric login reply has JSON-RPC version");
	if (reply) json_value_free(reply);
	client->id_str = "work-check";
	zano_eth_get_work(client);
	reply = response();
	work = reply ? json_get_object(reply, "result") : nullptr;
	check(reply && string(json_get_string(reply, "id") ?: "") == "work-check" &&
		string(json_get_string(reply, "jsonrpc") ?: "") == "2.0" &&
		work && work->type == json_array && work->u.array.length == 4 &&
		string(work->u.array.values[2]->u.string.ptr) == "0x" + client->share_target.ToString() &&
		client->jobid_sent == job->id, "getWork echoes string ID and records the supplied job");
	if (reply) json_value_free(reply);
	client->id_str = nullptr;
	// A protocol probe must never authorize a session or allow proof submits.
	g_list_client.Delete(client);
	client->jobid_sent = 0;
	client->is_ethproxy = false;
	check(!zano_eth_get_work(client), "unauthenticated work probe closes instead of waiting for socket timeout");
	reply = response();
	check(reply && json_get_object(reply, "error") && client->jobid_sent == 0 &&
		string(json_get_string(reply, "jsonrpc") ?: "") == "2.0" && !g_list_client.Find(client),
		"getWork before login remains unauthorized");
	if (reply) json_value_free(reply);
	zano_eth_submit_work(client, nullptr);
	reply = response();
	check(reply && json_get_object(reply, "error") && client->submit_bad == 0,
		"submit before login is rejected before proof processing");
	if (reply) json_value_free(reply);
	g_list_client.AddTail(client);
	client->is_ethproxy = false;
	client_send_result(client, "true");
	reply = response();
	check(reply && !json_get_string(reply, "jsonrpc"), "native Stratum reply retains its original envelope");
	if (reply) json_value_free(reply);
	client->is_ethproxy = true;
	client->share_target = zano_diff_to_target(1);
	client->difficulty_actual = 1;
	g_stratum_speed_slot_secs = 10;
	auto submit = [&](const string& wire_nonce, const string& wire_header, const string& wire_mix) {
		json_value *params = parse("[\"" + wire_nonce + "\",\"" + wire_header + "\",\"" + wire_mix + "\"]");
		zano_eth_submit_work(client, params);
		json_value_free(params);
		char response[2048] = {};
		int n = recv(sockets[1], response, sizeof(response) - 1, MSG_DONTWAIT);
		check(n > 0, "submit responds");
		return string(response);
	};
	check(submit("0x0000000000000000", header_hash, "0X" + mix_zero).find("\"result\":true") != string::npos,
		"prefixed nonce and independently prefixed mix accepted");
	check(submit("0000000000000000", "0x" + header_hash, mix_zero).find("Duplicate share") != string::npos,
		"replayed proof rejected");
	check(submit("0x00000000000000000", header_hash, mix_zero).find("\"result\":false") != string::npos,
		"overlong nonce rejected rather than truncated");
	check(job->lock_count == 0, "submit error preserves job reference count");
	// A network block is valid even when vardiff is harder than the network.
	templ->zano_submissions.clear();
	strcpy(templ->eth_target, "1");
	client->share_target = zano_diff_to_target(2);
	header_nonce = 0;
	check(submit("0x0000000000000000", header_hash, mix_zero).find("\"result\":true") != string::npos &&
		job->block_found, "network block accepted below worker difficulty");
	close(sockets[0]); close(sockets[1]);
	g_list_client.Delete(client);
	g_list_job.Delete(old); g_list_job.Delete(job);
	delete client; delete old; delete job; delete templ; delete coin;
	g_rpc_mock_handler = NULL;
}
} // namespace

int main(int argc, char **argv)
{
	g_current_algo = stratum_find_algo("progpowz");
	stratum_set_algo_flags(g_current_algo);
	test_hashes(argc > 1 ? argv[1] : "vectors/progpowz.txt");
	test_targets();
	test_initial_difficulty();
	test_work_and_submit();
	printf("zanocheck: %d failure(s)\n", failures);
	return failures ? 1 : 0;
}
