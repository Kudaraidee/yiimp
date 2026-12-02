// Zano (ProgPoWZ) work source: GBT with header_hash.

#ifndef YAAMP_ZANO_WORK_H
#define YAAMP_ZANO_WORK_H

// stratum.h is assumed to be included by the includer.

bool zano_build_template(YAAMP_COIND *coind, YAAMP_JOB_TEMPLATE *templ);
bool zano_submit(YAAMP_CLIENT *client, json_value *json_params);
bool zano_eth_get_work(YAAMP_CLIENT *client);
bool zano_eth_submit_work(YAAMP_CLIENT *client, json_value *json_params);
void zano_job_mining_notify_buffer(YAAMP_JOB *job, YAAMP_CLIENT *client, char *buffer);
bool zano_build_block_blob(const string& templ, uint64_t nonce, string& blob);
bool zano_submit_block(YAAMP_COIND *coind, YAAMP_JOB_TEMPLATE *templ, uint64_t nonce,
	char *blockhash, size_t blockhash_size);

#endif
