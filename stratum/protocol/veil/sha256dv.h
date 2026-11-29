#ifndef PROTOCOL_VEIL_SHA256DV_H
#define PROTOCOL_VEIL_SHA256DV_H

// Veil sha256d: the node assembles the block and returns the 80-byte header
// (nVersion, dataHash, merkle, nTime, nNonce64 = 0) as "sharpcheader".

bool sha256dv_build_template(YAAMP_COIND *coind, YAAMP_JOB_TEMPLATE *templ);
void sha256dv_job_mining_notify_buffer(YAAMP_JOB *job, YAAMP_CLIENT *client, char *buffer, int gen);
bool sha256dv_submit(YAAMP_CLIENT *client, json_value *json_params);

// header with ntime and the 64-bit nonce (lo word first) filled in
bool sha256dv_build_header(const char *sharpcheader, uint32_t ntime, uint32_t nonce_lo,
	uint32_t nonce_hi, uint8_t header[80]);
uint32_t sha256dv_nonce_hi(const char *extranonce1, int gen);

#endif
