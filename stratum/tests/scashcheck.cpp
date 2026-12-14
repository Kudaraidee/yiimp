// Offline accepted-block persistence: no RandomX allocation, node or database.
#include "../client_submit.cpp"

extern json_value *(*g_rpc_mock_handler)(const char *, const char *);
namespace {
int failures = 0;
bool mock_accept = true;
int submissions = 0;
void check(bool ok, const char *label)
{
	if (!ok) { fprintf(stderr, "FAIL %s\n", label); failures++; }
}
json_value *mock_rpc(const char *method, const char *)
{
	check(!strcmp(method, "submitblock"), "only submitblock is called");
	submissions++;
	const char *reply = mock_accept ? "{\"result\":null,\"error\":null}" :
		"{\"result\":\"bad-block\",\"error\":null}";
	return json_parse(reply, strlen(reply));
}
}
int main()
{
	g_current_algo = stratum_find_algo("randomscash");
	stratum_set_algo_flags(g_current_algo);
	g_rpc_mock_handler = mock_rpc;
	YAAMP_COIND coin{};
	coin.id = 10;
	coin.hassubmitblock = true;
	strcpy(coin.symbol, "SCASH");
	strcpy(coin.name, "Satoshicash");
	coin.powlimit_bits = 256;
	YAAMP_JOB_TEMPLATE templ{};
	templ.height = 158181;
	templ.txcount = 1;
	strcpy(templ.nbits, "1d00ffff");
	YAAMP_JOB job{};
	job.coind = &coin;
	job.templ = &templ;
	YAAMP_SOCKET sock{};
	strcpy(sock.ip, "127.0.0.1");
	YAAMP_CLIENT client{};
	client.userid = 18;
	client.workerid = 3299;
	client.sock = &sock;
	YAAMP_JOB_VALUES values{};
	strcpy(values.header_be, string(224, '0').c_str());
	strcpy(values.hash_be, string(64, '0').c_str());
	unsigned char digest[32];
	char hex[65] = {};
	sha256_double_hash((char *) values.header_bin, (char *) digest, 112);
	hexlify(hex, digest, 32);
	string_be(hex, values.block_hash_be);
	char empty[] = "";
	client_do_submit(&client, &job, &values, empty, empty, empty, empty, 0);
	check(job.block_found && submissions == 1, "node accepted the synthetic block");
	check(g_list_block.count == 1, "one found block recorded");
	if (g_list_block.first) {
		auto *block = (YAAMP_BLOCK *) g_list_block.first->data;
		check(block->userid == 18 && block->workerid == 3299, "actual submitting account and worker retained");
		check(block->confirmed && !strcmp(block->hash, values.block_hash_be),
			"SHA256d block ID persists without blocknotify");
		check(strcmp(block->hash, values.hash_be) != 0, "PoW commitment is not mistaken for block ID");
		g_list_block.Delete(block);
		delete block;
	}
	mock_accept = false;
	job.block_found = false;
	client_do_submit(&client, &job, &values, empty, empty, empty, empty, 0);
	check(!job.block_found && g_list_block.count == 0, "node rejection does not record a finder");
	g_rpc_mock_handler = nullptr;
	printf("scashcheck: %d failure(s)\n", failures);
	return failures ? 1 : 0;
}
