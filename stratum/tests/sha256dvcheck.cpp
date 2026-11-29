// sha256dvcheck: Veil sha256d header, nonce split and notify; expected values
// from an independent model of the proxy header and the miner's stage2 buffer

#include "../stratum.h"

#include <cstdio>
#include <cstring>

namespace
{

int failures = 0;

void check(bool ok, const char *label)
{
	if (!ok) {
		fprintf(stderr, "FAIL %s\n", label);
		failures++;
	}
}

// version 0x31000000, dataHash 10..2f, merkle 40..5f, ntime 0x6781a3c5, nonce 0
const char *sharpcheader =
	"00000031101112131415161718191a1b1c1d1e1f202122232425262728292a2b2c2d2e2f"
	"404142434445464748494a4b4c4d4e4f505152535455565758595a5b5c5d5e5f"
	"c5a381670000000000000000";

void test_header()
{
	uint8_t header[80], hash[32];
	char hex[65];
	check(sha256dv_build_header(sharpcheader, 0x6781a3c5, 0x89abcdef, 0x01234567, header), "header built");
	sha256_double_hash((const char *) header, (char *) hash, 80);
	hexlify(hex, hash, 32);
	check(!strcmp(hex, "59762d30610780296b1c69806014d99033373ef1afb256b174fed735fd594ba4"), "pow hash");

	check(!sha256dv_build_header("00", 0, 0, 0, header), "short header refused");
}

void test_nonce_hi()
{
	check(sha256dv_nonce_hi("8100ab12", 0) == 0xab120000, "nonce_hi base");
	check(sha256dv_nonce_hi("8100ab12", 3) == 0xab121800, "nonce_hi resend");
	check(sha256dv_nonce_hi("8100ab13", 0) - sha256dv_nonce_hi("8100ab12", 0) == 0x10000, "nonce_hi spacing");
}

void test_notify()
{
	YAAMP_JOB_TEMPLATE *templ = new YAAMP_JOB_TEMPLATE();
	strcpy(templ->veil_header, sharpcheader);
	strcpy(templ->version, "31000000");
	strcpy(templ->ntime, "6781a3c5");
	strcpy(templ->nbits, "1c08d455");
	templ->height = 3128878;
	templ->txcount = 0;

	YAAMP_JOB *job = new YAAMP_JOB();
	job->id = 0x1234;
	job->templ = templ;
	YAAMP_CLIENT *client = new YAAMP_CLIENT();
	strcpy(client->extranonce1, "8100ab12");

	char buffer[1024], expected[1024];
	sha256dv_job_mining_notify_buffer(job, client, buffer, 0);
	snprintf(expected, sizeof(expected),
		"{\"id\":null,\"method\":\"mining.notify\",\"params\":[\"1234\",%u,"
		"\"101112131415161718191a1b1c1d1e1f202122232425262728292a2b2c2d2e2f\","
		"\"5f5e5d5c5b5a595857565554535251504f4e4d4c4b4a49484746454443424140\","
		"\"\",%u,\"1c08d455\",%u,true,3128878,1]}\n",
		0x31000000u, 0x6781a3c5u, 0xab120000u);
	check(!strcmp(buffer, expected), "notify fields");

	delete client;
	delete job;
	delete templ;
}

} // namespace

int main(int argc, char **argv)
{
	test_header();
	test_nonce_hi();
	test_notify();

	if (failures) {
		fprintf(stderr, "sha256dvcheck: %d failure(s)\n", failures);
		return 1;
	}
	printf("sha256dvcheck: header, nonce split and notify ok\n");
	return 0;
}
