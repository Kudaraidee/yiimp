
#include "stratum.h"
#include "protocol/zano/work.h"
#include "algos/randomx/randomscash.h"

uint64_t lyra2z_height = 0;

// Standard Stratum v1 miners build the 80-byte header from the job fields
// without yiimp's extra 2-byte-word shuffling. Rebuild that header here so
// their shares (and any blocks they find) validate against the same bytes the
// miner hashed.
static void reverse_hex32(char *out, const char *in)
{
	for (int i = 0; i < 4; i++) memcpy(out + i*2, in + (3-i)*2, 2);
	out[8] = '\0';
}

bool homescrypt_uses_gpuminer_job(const YAAMP_CLIENT *client)
{
	const char *version = client ? client->version : NULL;
	return version && strstr(version, "gpuminer");
}

double homescrypt_wire_difficulty(const YAAMP_CLIENT *client, double difficulty)
{
	// gpuminer reports/accepts difficulty against Lumenite's full 256-bit
	// block powlimit (0x3ffff << 224). yiimp's share target uses 0xffff << 208.
	// Convert pool difficulty to the miner's scale before sending it on the
	// wire; validation converts the resulting full hash back to pool scale.
	static const double scale = ((double)0x3ffff / (double)0xffff) * 65536.0;
	return (is_homescrypt && homescrypt_uses_gpuminer_job(client)) ? difficulty * scale : difficulty;
}

static void homescrypt_standard_header_ex(YAAMP_JOB_VALUES *values, YAAMP_JOB_TEMPLATE *templ,
	const char *ntime, const char *nonce)
{
	unsigned char coinbase_bin[1024];
	binlify(coinbase_bin, values->coinbase);

	char coinhash[128];
	sha256_double_hash_hex((char *)coinbase_bin, coinhash, strlen(values->coinbase)/2);
	string merkleroot = merkle_with_first(templ->txsteps, coinhash);

	char version[16], ntime_le[16], nbits_le[16], prevhash_le[128] = {0};
	reverse_hex32(version, templ->version);
	reverse_hex32(ntime_le, ntime);
	reverse_hex32(nbits_le, templ->nbits);
	// yiimp advertises prevhash with each 32-bit word byte-reversed; the raw
	// serialized header needs the original byte order.
	ser_string_be(templ->prevhash_be, prevhash_le, 8);

	// merkle_with_first() already returns the internal-order root used in the
	// serialized header (verified against Lumenite block 45420).

	// Standard Stratum miners submit the nonce in the opposite byte order
	// from the serialized header: ccminer sends the little-endian hex of its
	// counter, while xmrig-derived gpuminer sends the big-endian hex. In both
	// cases reversing the four bytes reproduces the 32-bit nonce word the
	// miner actually hashed.
	char header_nonce[16] = {0};
	reverse_hex32(header_nonce, nonce);

	sprintf(values->header, "%s%s%s%s%s%s", version, prevhash_le,
		merkleroot.c_str(), ntime_le, nbits_le, header_nonce);
	strcpy(values->header_be, values->header);
	binlify(values->header_bin, values->header_be);

	g_current_algo->hash_function((char *)values->header_bin, (char *)values->hash_bin, 80);
	hexlify(values->hash_hex, values->hash_bin, 32);
	string_be(values->hash_hex, values->hash_be);
}

static void homescrypt_standard_header(YAAMP_JOB_VALUES *values, YAAMP_JOB_TEMPLATE *templ,
	const char *ntime, const char *nonce)
{
	homescrypt_standard_header_ex(values, templ, ntime, nonce);
}


//#define MERKLE_DEBUGLOG
//#define DONTSUBMIT

bool build_submit_values(YAAMP_JOB_VALUES *submitvalues, YAAMP_JOB_TEMPLATE *templ,
	const char *nonce1, const char *nonce2, const char *ntime, const char *nonce,
	uint32_t versionbits, bool compute_hash)
{
	STRFMT(submitvalues->coinbase, "%s%s%s%s", templ->coinb1, nonce1, nonce2, templ->coinb2);
	int coinbase_len = strlen(submitvalues->coinbase);

	unsigned char coinbase_bin[sizeof(submitvalues->coinbase)/2];
	memset(coinbase_bin, 0, sizeof(coinbase_bin));
	binlify(coinbase_bin, submitvalues->coinbase);

	char doublehash[128];
	memset(doublehash, 0, 128);

	// some (old) wallet/algos need a simple SHA256 (blakecoin, whirlcoin, groestlcoin...)
	YAAMP_HASH_FUNCTION merkle_hash = sha256_double_hash_hex;
	if (g_current_algo->merkle_func)
		merkle_hash = g_current_algo->merkle_func;
	merkle_hash((char *)coinbase_bin, doublehash, coinbase_len/2);

	string merkleroot = merkle_with_first(templ->txsteps, doublehash);
	ser_string_be(merkleroot.c_str(), submitvalues->merkleroot_be, 8);

	// for p2wpkh
	if (templ->is_p2wpkh) {
		STRFMT(submitvalues->coinbase, "%s%s%s%s", templ->coinb1_p2wpkh, nonce1, nonce2, templ->coinb2_p2wpkh);
	}

	if(templ->isbitcash) {
		STRFMT(submitvalues->coinbase, "%s%s%s%s", templ->coinforsubmitb1, nonce1, nonce2, templ->coinforsubmitb2);
	}

#ifdef MERKLE_DEBUGLOG
	printf("merkle root %s\n", merkleroot.c_str());
#endif

	if (is_randomscash)
	{
		// Scash extends the Bitcoin header with a trailing 32-byte hashRandomX
		// field. It is zero while R and the RandomX commitment are derived,
		// then filled with R for the block submitted to the node.
		sprintf(submitvalues->header, "%s%s%s%s%s%s%s", templ->version, templ->prevhash_be,
			submitvalues->merkleroot_be, ntime, templ->nbits, nonce,
			"0000000000000000000000000000000000000000000000000000000000000000");
		ser_string_be(submitvalues->header, submitvalues->header_be, 112/4);
		binlify(submitvalues->header_bin, submitvalues->header_be);

		unsigned char rx_hash[32];
		unsigned char commitment[32];
		uint64_t epoch_duration = templ->rx_epoch_duration ? templ->rx_epoch_duration : 604800;
		if (!randomscash_calculate(submitvalues->header_bin, strtoul(ntime, NULL, 16),
			epoch_duration, rx_hash, commitment))
		{
			debuglog("randomscash: RandomX verification unavailable\n");
			return false;
		}

		// The commitment, not the SHA256d block hash, is the mined value used
		// for share and coin difficulty comparisons.
		memcpy(submitvalues->hash_bin, commitment, 32);
		hexlify(submitvalues->hash_hex, submitvalues->hash_bin, 32);
		string_be(submitvalues->hash_hex, submitvalues->hash_be);

		char rx_hash_hex[65] = { 0 };
		hexlify(rx_hash_hex, rx_hash, 32);
		memcpy(submitvalues->header_be + 160, rx_hash_hex, 64);
		binlify(submitvalues->header_bin, submitvalues->header_be);

		sha256_double_hash((char *)submitvalues->header_bin,
			(char *)submitvalues->block_hash_bin, 112);
		hexlify(submitvalues->block_hash_hex, submitvalues->block_hash_bin, 32);
		string_be(submitvalues->block_hash_hex, submitvalues->block_hash_be);
		return true;
	}

	if (!strcmp(g_stratum_algo, "lbry")) {
		sprintf(submitvalues->header, "%s%s%s%s%s%s%s", templ->version, templ->prevhash_be, submitvalues->merkleroot_be,
			templ->claim_be, ntime, templ->nbits, nonce);
		ser_string_be(submitvalues->header, submitvalues->header_be, 112/4);
	} else if (strlen(templ->extradata_be) == 128) { // LUX SC
		sprintf(submitvalues->header, "%s%s%s%s%s%s%s", templ->version, templ->prevhash_be, submitvalues->merkleroot_be,
			ntime, templ->nbits, nonce, templ->extradata_be);
		ser_string_be(submitvalues->header, submitvalues->header_be, 36); // 80+64 / sizeof(u32)
	} else if (!strcmp(g_stratum_algo, "neoscrypt-xaya")) {
		STRFMT(submitvalues->xaya_header, "%s%s%s", templ->xaya_header, nonce1, nonce2);

		int xaya_header_len = strlen(submitvalues->xaya_header);
		binlify(submitvalues->xaya_header_bin, submitvalues->xaya_header);
		char xaya_merkle[128];
		memset(xaya_merkle, 0, 128);
		sha256_double_hash_hex((char *)submitvalues->xaya_header_bin, (char *)xaya_merkle, xaya_header_len/2);

		sprintf(submitvalues->header, "%s%s%s%s%s%s", "20000000","0000000000000000000000000000000000000000000000000000000000000000", xaya_merkle, ntime, templ->nbits,nonce);

		ser_string_be(submitvalues->header, submitvalues->header_be, 20);
	} else if (templ->needpriceinfo)
	{
		sprintf(submitvalues->header, "%s%s%s%s%s%s", templ->version, templ->prevhash_be, submitvalues->merkleroot_be,
			ntime, templ->nbits, nonce);
		ser_string_be(submitvalues->header, submitvalues->header_be, 20);
		STRADD(submitvalues->header_be, templ->priceinfo);
	} else
	{
		uint32_t templ_version = strtoul(templ->version, NULL, 16);
		if (versionbits != 0x00000000) { templ_version |= versionbits; 	}
		sprintf(submitvalues->header, "%08x%s%s%s%s%s", templ_version, templ->prevhash_be, submitvalues->merkleroot_be,
			ntime, templ->nbits, nonce);
		ser_string_be(submitvalues->header, submitvalues->header_be, 20);
	}

	binlify(submitvalues->header_bin, submitvalues->header_be);

//	printf("%s\n", submitvalues->header_be);
	int header_len = strlen(submitvalues->header)/2;
	if (compute_hash)
	{
		g_current_algo->hash_function((char *)submitvalues->header_bin, (char *)submitvalues->hash_bin, header_len);

		hexlify(submitvalues->hash_hex, submitvalues->hash_bin, 32);
		string_be(submitvalues->hash_hex, submitvalues->hash_be);
	}
	return true;
}

void build_submit_values_equihash(YAAMP_JOB_VALUES *submitvalues, YAAMP_JOB_TEMPLATE *templ,
		const char *nonce1, const char *ntime, const char *nonce, const char *equihash_solution)
{

	STRSET(submitvalues->coinbase, templ->coinbase);
	int coinbase_len = strlen(submitvalues->coinbase);

	unsigned char coinbase_bin[sizeof(submitvalues->coinbase)/2];
	memset(coinbase_bin, 0, sizeof(coinbase_bin));
	binlify(coinbase_bin, submitvalues->coinbase);

	char doublehash[128];
	memset(doublehash, 0, 128);

	YAAMP_HASH_FUNCTION merkle_hash = sha256_double_hash_hex;
	if (g_current_algo->merkle_func)
		merkle_hash = g_current_algo->merkle_func;
	merkle_hash((char *)coinbase_bin, doublehash, coinbase_len/2);

	// per call: submits run in the client threads
	char version_reversed[1024] = { 0 };
	char prev_hash_reversed[1024] = { 0 };
	char merkleroot_reversed[1024] = { 0 };
	char finalsaplingroot_reversed[1024] = { 0 };
	char time_reversed[1024] = { 0 };
	char bits_reversed[1024] = { 0 };

	string_be(templ->version, version_reversed);
	string_be(templ->prevhash_hex, prev_hash_reversed);
	string_be(templ->merkleroot, merkleroot_reversed);
	string_be(templ->saplingroothash, finalsaplingroot_reversed);
	string_be(templ->ntime, time_reversed);
	string_be(templ->nbits, bits_reversed);

	string merkleroot = merkle_with_first(templ->txsteps, doublehash);
	string_be(merkleroot.c_str(), submitvalues->merkleroot_be);

#ifdef MERKLE_DEBUGLOG
	printf("values\nversion %s\n prevhash_be %s\n merkle root %s\n",
				version_reversed,
				prev_hash_reversed,
				submitvalues->merkleroot_be);
	printf("saplingroothash %s\n ntime %s\n nbits %s\n nonce1 %s\n nonce %s\n",
				finalsaplingroot_reversed,
				time_reversed, bits_reversed, nonce1, nonce);
#endif
	// Verus PBaaS (solution version > 6): the header nonce is the node's
	char header_nonce[160];
	snprintf(header_nonce, sizeof(header_nonce), "%s%s", nonce1, nonce);
	if (is_verus && templ->verus_nonce[0] && strlen(templ->verus_solution) >= 8)
	{
		unsigned char v[4];
		char vhex[9];
		memcpy(vhex, templ->verus_solution, 8);
		vhex[8] = 0;
		binlify(v, vhex);
		if ((v[0] | (v[1] << 8) | (v[2] << 16) | ((uint32_t) v[3] << 24)) > 6)
		{
			string_be(templ->verus_nonce, header_nonce);
			header_nonce[64] = 0;
		}
	}

	sprintf(submitvalues->header, "%s%s%s%s%s%s%s",
				version_reversed,
				prev_hash_reversed,
				merkleroot.c_str(),
				finalsaplingroot_reversed,
				time_reversed, bits_reversed, header_nonce);

	STRSET(submitvalues->solution_hex, equihash_solution);
	binlify((unsigned char*)submitvalues->solution_bin, submitvalues->solution_hex);

	// strip solution size
	int equihash_solution_start = 0;
	if (strlen(equihash_solution) > 6) {
		if (submitvalues->solution_bin[0] < 0xfd) equihash_solution_start = 1;
		else equihash_solution_start = 3;
		binlify((unsigned char*)submitvalues->solution_bin, submitvalues->solution_hex + (equihash_solution_start*2));
	}

	binlify((unsigned char*)submitvalues->header_bin, submitvalues->header);

	// header_be contains full header+solution, not bigendian header
	char header_solution_bin[8192]; memset(header_solution_bin,0,8192);

	STRFMT(submitvalues->header_be, "%s%s", submitvalues->header, equihash_solution);
	int header_solution_len = strlen(submitvalues->header_be)/2;
	binlify((unsigned char*)header_solution_bin, submitvalues->header_be);

	g_current_algo->hash_function((char *)header_solution_bin, (char *)submitvalues->hash_bin, header_solution_len);

	hexlify(submitvalues->hash_hex, submitvalues->hash_bin, 32);
	string_be(submitvalues->hash_hex, submitvalues->hash_be);
}

/////////////////////////////////////////////

static void create_decred_header(YAAMP_JOB_TEMPLATE *templ, YAAMP_JOB_VALUES *out,
	const char *ntime, const char *nonce, const char *nonce1, const char *nonce2, const char *vote, bool usegetwork)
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

	memcpy(&header, templ->header, sizeof(header));

	// extranonce1 at offset 144, extranonce2 at 148, nonce as raw header bytes
	memset(header.extra, 0, 32);
	binlify((unsigned char *) &header.nonce, nonce);

	if (strcmp(vote, "")) {
		uint16_t votebits = 0;
		sscanf(vote, "%04hx", &votebits);
		header.votebits = (header.votebits & 1) | (votebits & 0xfffe);
	}

	binlify(header.extra, nonce1);
	binlify(header.extra + 4, nonce2);

	hexlify(out->header, (const unsigned char*) &header, 180);
	memcpy(out->header_bin, &header, sizeof(header));
}

void build_submit_values_decred(YAAMP_JOB_VALUES *submitvalues, YAAMP_JOB_TEMPLATE *templ,
	const char *nonce1, const char *nonce2, const char *ntime, const char *nonce, const char *vote, bool usegetwork)
{
	if (!usegetwork) {
		// not used yet
		char doublehash[128] = { 0 };

		STRFMT(submitvalues->coinbase, "%s%s%s%s", templ->coinb1, nonce1, nonce2, templ->coinb2);
		int coinbase_len = strlen(submitvalues->coinbase);

		unsigned char coinbase_bin[sizeof(submitvalues->coinbase)/2];
		memset(coinbase_bin, 0, sizeof(coinbase_bin));
		binlify(coinbase_bin, submitvalues->coinbase);

		YAAMP_HASH_FUNCTION merkle_hash = sha256_double_hash_hex;
		if (g_current_algo->merkle_func)
			merkle_hash = g_current_algo->merkle_func;
		merkle_hash((char *)coinbase_bin, doublehash, coinbase_len/2);

		string merkleroot = merkle_with_first(templ->txsteps, doublehash);
		ser_string_be(merkleroot.c_str(), submitvalues->merkleroot_be, 8);

#ifdef MERKLE_DEBUGLOG
		printf("merkle root %s\n", merkleroot.c_str());
#endif
	}
	create_decred_header(templ, submitvalues, ntime, nonce, nonce1, nonce2, vote, usegetwork);

	int header_len = strlen(submitvalues->header)/2;
	g_current_algo->hash_function((char *)submitvalues->header_bin, (char *)submitvalues->hash_bin, header_len);

	hexlify(submitvalues->hash_hex, submitvalues->hash_bin, 32);
	string_be(submitvalues->hash_hex, submitvalues->hash_be);

	// the block id is still BLAKE-256 of the header
	decred_block_hash((char *)submitvalues->header_bin, (char *)submitvalues->block_hash_bin, header_len);
	hexlify(submitvalues->block_hash_hex, submitvalues->block_hash_bin, 32);
	string_be(submitvalues->block_hash_hex, submitvalues->block_hash_be);
}

/////////////////////////////////////////////////////////////////////////////////

// Aux proof of work for a merged-mined coin (getauxblock/submitauxblock):
// parent coinbase, parent hash, parent merkle branch, aux merkle branch and
// parent header. No side effects, so templcheck can print it.
string client_build_auxpow(YAAMP_JOB_TEMPLATE *templ, YAAMP_JOB_VALUES *submitvalues, YAAMP_COIND_AUX *aux)
{
	char hex[16];
	string out = submitvalues->coinbase;			// parent coinbase
	// DASH based aux coins like OSMI use different serialized byte stream
	// todo: needs some fine tuning for old-style coins like UIS on x11
	if (strcmp(g_stratum_algo, "x11"))
		out += submitvalues->hash_be;			// parent hash

	// parent merkle steps
	snprintf(hex, sizeof(hex), "%02x", (unsigned char)templ->txsteps.size());
	out += hex;
	for (vector<string>::const_iterator i = templ->txsteps.begin(); i != templ->txsteps.end(); ++i)
		out += *i;
	out += "00000000";

	// aux merkle steps
	vector<string> lresult = coind_aux_merkle_branch(templ->auxs, templ->auxs_size, aux->index);
	snprintf(hex, sizeof(hex), "%02x", (unsigned char)lresult.size());
	out += hex;
	for (vector<string>::const_iterator i = lresult.begin(); i != lresult.end(); ++i)
		out += *i;
	snprintf(hex, sizeof(hex), "%02x000000", (unsigned char)aux->index);
	out += hex;

	out += submitvalues->header_be;				// parent header
	return out;
}

// Full block for submitblock: header, tx count, coinbase, transactions and
// the coin specific parts. No side effects except templ->xaya_nbits.
string client_build_block(YAAMP_COIND *coind, YAAMP_JOB_TEMPLATE *templ, YAAMP_JOB_VALUES *submitvalues)
{
	char count_hex[COMPACTSIZE_HEX];
	ser_compactsize(templ->txcount, count_hex);

	string out;
	if (!strcmp("sha256csm", g_current_algo->name)) {
		out = submitvalues->header_be;
		out += "0000000000000000000000000000000000000000000000000000000000000000";
		out += count_hex;
		out += submitvalues->coinbase;
	} else if (!strcmp(g_stratum_algo, "neoscrypt-xaya")) {
		string_be(templ->nbits, &templ->xaya_nbits[0]);
		out = submitvalues->xaya_header;
		out += "02";
		out += templ->xaya_nbits;
		out += submitvalues->header;
		out += count_hex;
		out += templ->xaya_coinbase;
	} else {
		out = submitvalues->header_be;
		out += count_hex;
		out += submitvalues->coinbase;
	}

	if (g_current_algo->name && !strcmp("jha", g_current_algo->name)) {
		// block header of 88 bytes
		out = submitvalues->header_be;
		out += "8400000008000000";
		out += count_hex;
		out += submitvalues->coinbase;
	}

	for (vector<string>::const_iterator i = templ->txdata.begin(); i != templ->txdata.end(); ++i)
		out += *i;

	// POS coins need a zero byte appended to block, the daemon replaces it with the signature
	if (coind->pos)
		out += "00";

	if (!strcmp("DCR", coind->rpcencoding)) {
		// regenerated header; getwork wants the node's padding back as well
		char hex[2 * 192 + 1];
		int len = coind->usegetwork && templ->decred_data_len > 180 ? templ->decred_data_len : 180;
		hexlify(hex, submitvalues->header_bin, len);
		out = hex;
	}

	if (templ->mweb) {
		out += "01";
		out += templ->mweb;
	}
	return out;
}

static void client_do_submit(YAAMP_CLIENT *client, YAAMP_JOB *job, YAAMP_JOB_VALUES *submitvalues,
	char *extranonce2, char *ntime, char *nonce, char *vote, uint32_t versionmask)
{
	YAAMP_COIND *coind = job->coind;
	YAAMP_JOB_TEMPLATE *templ = job->templ;

	if(job->block_found) return;
	if(job->deleted) return;


	uint64_t hash_int = 0; uint64_t coin_target = 0;
	if (is_equihash) {
		hash_int = get_equihash_difficulty(submitvalues->hash_bin);
	}
	else {
		hash_int = get_hash_difficulty(submitvalues->hash_bin);
	}

	coin_target = decode_compact(templ->nbits, (is_equihash)? 19 : 25);
	if (templ->nbits && !coin_target) coin_target = 0xFFFF000000000000ULL;

	bool block_hash_ok = (hash_int <= coin_target);
	if (is_homescrypt)
	{
		// Lumenite Core validates the full 256-bit HomeScrypt digest against
		// the compact target. The generic 64-bit get_hash_difficulty() value
		// ignores the two most significant bytes and can mark non-block shares
		// as block candidates, causing pointless submitblock rejections.
		uint256 hash256;
		memcpy(hash256.begin(), submitvalues->hash_bin, 32);
		arith_uint256 full_hash = UintToArith256(hash256);
		arith_uint256 full_target;
		bool negative = false, overflow = false;
		full_target.SetCompact((uint32_t)strtoul(templ->nbits, NULL, 16), &negative, &overflow);
		block_hash_ok = !negative && !overflow && full_hash <= full_target;
	}

	// do aux first
	for(int i=0; i<templ->auxs_size; i++)
	{
		if(!templ->auxs[i]) continue;
		YAAMP_COIND *coind_aux = templ->auxs[i]->coind;

		if(!coind_aux || !strcmp(coind->symbol, coind_aux->symbol2))
			continue;

		CommonLock(&coind_aux->aux_mutex);


		YAAMP_COIND_AUX *current_aux;
		current_aux = templ->auxs[i];

		unsigned char target_aux[1024];
		binlify(target_aux, current_aux->target);

		uint64_t coin_target_aux = get_hash_difficulty(target_aux);
		if ((hash_int <= coin_target_aux) && (!current_aux->skip_submitblock))
		{
			string auxpow = client_build_auxpow(templ, submitvalues, current_aux);

			bool b = coind_submitgetauxblock(coind_aux, current_aux->hash, auxpow.c_str());
			if(b)
			{
				debuglog("*** ACCEPTED %s %d (+1)\n", coind_aux->name, coind_aux->height);

				block_add(client->userid, client->workerid, coind_aux->id, coind_aux->height,
							target_to_diff_coin(coin_target_aux, coind_aux->powlimit_bits - ((is_equihash)? 0 : 16)),
							target_to_diff_coin(hash_int, coind_aux->powlimit_bits - ((is_equihash)? 0 : 16)),
							current_aux->hash, "", 0,client->solo);
				
				if(!strcmp(coind_aux->lastnotifyhash, current_aux->hash)) {
					block_confirm(coind_aux->id, current_aux->hash);
				}
			}

			else
				debuglog("%s %d REJECTED\n", coind_aux->name, coind_aux->height);

			// tag block as submitted
			current_aux->skip_submitblock = true;
		}
		CommonUnlock(&coind_aux->aux_mutex);
	}

	if(block_hash_ok)
	{
		string block = client_build_block(coind, templ, submitvalues);

		bool b = coind_submit(coind, block.c_str());
		if(b)
		{
			debuglog("*** ACCEPTED %s %d (diff %g) by %s (id: %d)\n", coind->name, templ->height,
						target_to_diff_coin(hash_int, coind->powlimit_bits - ((is_equihash)? 0 : 16)),
						client->sock->ip, client->userid);

			job->block_found = true;

			char doublehash2[128];
			memset(doublehash2, 0, 128);

			YAAMP_HASH_FUNCTION merkle_hash = sha256_double_hash_hex;
			//if (g_current_algo->merkle_func)
			//	merkle_hash = g_current_algo->merkle_func;

			if(!strcmp(g_stratum_algo, "neoscrypt-xaya")) {
				merkle_hash((char *) submitvalues->xaya_header_bin, doublehash2, strlen(submitvalues->header_be) / 2);
			} else {
				merkle_hash((char *) submitvalues->header_bin, doublehash2, strlen(submitvalues->header_be) / 2);
			}

      // isnt perfect, but it works
 //     if(strcmp(coind->symbol, "SIN") == 0)
 //       x22i_hash_hex((char *)submitvalues->header_bin, doublehash2, strlen(submitvalues->header_be)/2);

			char hash1[1024];
			memset(hash1, 0, 1024);

			string_be(doublehash2, hash1);

			const bool is_dcr = !strcmp("DCR", coind->rpcencoding);
			if(coind->usegetwork && is_dcr) {
				// block id is BLAKE-256, not the PoW hash
				strcpy(hash1, submitvalues->block_hash_hex);
			}

			// FDCX uses FDCXHash for consensus PoW, but the block ID is the
			// SHA256d hash of the 80-byte header. hash1 already carries that.
			const char *block_hash = is_fdcxhash ? hash1 :
				((is_randomscash || is_dcr) ? submitvalues->block_hash_be : submitvalues->hash_be);

			block_add(client->userid, client->workerid, coind->id, templ->height,
				target_to_diff_coin(coin_target, coind->powlimit_bits - ((is_equihash)? 0 : 16)),
				target_to_diff_coin(hash_int, coind->powlimit_bits - ((is_equihash)? 0 : 16)),
				hash1, block_hash, templ->has_segwit_txs, client->solo);

			if(!strcmp("DCR", coind->rpcencoding)) {
				// delay between dcrd and dcrwallet
				sleep(1);
			}

			// RandomScash has a SHA256d block ID distinct from its PoW
			// commitment. A successful submitblock already verifies acceptance;
			// persist the actual finder without depending on a daemon notifier.
			// Like RandomScash, FDCX's block ID differs from the PoW hash.
			// A successful submitblock already verifies acceptance, so confirm
			// the block with the SHA256d ID without requiring blocknotify.
			if(is_randomscash || is_fdcxhash || !strcmp(coind->lastnotifyhash, block_hash)) {
				block_confirm(coind->id, block_hash);
			}

			if (g_debuglog_hash) {
				debuglog("--------------------------------------------------------------\n");
				debuglog("hash1 %s\n", hash1);
				debuglog("hash2 %s\n", block_hash);
			}
		}

		else {
			debuglog("*** REJECTED :( %s block %d %d txs\n", coind->name, templ->height, templ->txcount);
			rejectlog("REJECTED %s block %d\n", coind->symbol, templ->height);
			if (g_debuglog_hash) {
				//debuglog("block %s\n", block.c_str());
				debuglog("--------------------------------------------------------------\n");
			}
		}
	}
}

bool dump_submit_debug(const char *title, YAAMP_CLIENT *client, YAAMP_JOB *job, char *extranonce2, char *ntime, char *nonce)
{
	debuglog("ERROR %s, %s subs %d, job %x, %s, id %x, %d, %s, %s %s\n",
		title, client->sock->ip, client->extranonce_subscribe, job? job->id: 0, client->extranonce1,
		client->extranonce1_id, client->extranonce2size, extranonce2, ntime, nonce);
	return true;
}

void client_submit_error(YAAMP_CLIENT *client, YAAMP_JOB *job, int id, const char *message, char *extranonce2, char *ntime, char *nonce)
{
	client_log_submit(client, (job && job->deleted)? "stale job, ignored": message);

//	if(job->templ->created+2 > time(NULL))
	if(job && job->deleted)
		client_send_result(client, "true");

	else
	{
		client_send_error(client, id, message);
		share_add(client, job, false, extranonce2, ntime, nonce, 0, id, 0);

		client->submit_bad++;
		if (g_debuglog_hash) {
			dump_submit_debug(message, client, job, extranonce2, ntime, nonce);
		}
	}

	object_unlock(job);
}

bool client_submit(YAAMP_CLIENT *client, json_value *json_params)
{
	client->submit_share_diff = -1;

	if (is_nebhash)
		return nebhash_submit(client, json_params);

	if (is_sha256dv)
		return sha256dv_submit(client, json_params);

	if (is_eth)
	{
		if (client->is_xhash_kawpow)
			return ethash_kawpow_submit(client, json_params);
		return ethash_submit(client, json_params);
	}

	// simple backport, will need some rework
	if (is_meraki) {
		return meraki_submit(client, json_params);
	}

	if (is_zano) {
		return zano_submit(client, json_params);
	}

	if (is_progpow && !is_meraki) {
		return kawpow_submit(client, json_params);
	}
	// submit(worker_name, jobid, extranonce2, ntime, nonce):
	if(json_params->u.array.length<5 || !valid_string_params(json_params)) {
		debuglog("%s - %s bad message\n", client->username, client->sock->ip);
		client->submit_bad++;
		return false;
	}


	char extranonce2[32] = { 0 };
	char extra[160] = { 0 };
	char nonce[80] = { 0 };
	char ntime[32] = { 0 };
	char vote[8] = { 0 };
	char versionbits[32] = { 0 };
	uint32_t versionmask = 0x00000000;
	char equihash_solution[2800] = { 0 };


	memset(extranonce2, 0, 32);
	memset(ntime, 0, 32);
	memset(nonce, 0, 64);
	memset(vote, 0, 8);
	memset(versionbits, 0, 32);
	memset(equihash_solution, 0, 2800);

	if (strlen(json_params->u.array.values[1]->u.string.ptr) > 32) {
		clientlog(client, "bad json, wrong jobid len");
		client->submit_bad++;
		return false;
	}
	int jobid = htoi(json_params->u.array.values[1]->u.string.ptr);
	int jobgen = client_jobid_gen(json_params->u.array.values[1]->u.string.ptr);

	if (is_equihash) {
		string_be(str_fits(json_params->u.array.values[2]->u.string.ptr, sizeof(ntime), "ntime"), ntime);
		STRSET(nonce, json_params->u.array.values[3]->u.string.ptr);
		if ((json_params->u.array.length == 5) &&
			(strlen(json_params->u.array.values[4]->u.string.ptr) <= 2800))
			STRSET(equihash_solution, json_params->u.array.values[4]->u.string.ptr);
	}
	else {
		strncpy(extranonce2, json_params->u.array.values[2]->u.string.ptr, 31);
		strncpy(ntime, json_params->u.array.values[3]->u.string.ptr, 31);
		strncpy(nonce, json_params->u.array.values[4]->u.string.ptr, 31);
	}

	string_lower(extranonce2);
	string_lower(ntime);
	string_lower(nonce);
	string_lower(equihash_solution);

	if (json_params->u.array.length == 6) {
		if (strstr(g_stratum_algo, "sha256")) {
			// get versionbits for asicboost
			strncpy(versionbits, json_params->u.array.values[5]->u.string.ptr, sizeof(versionbits) - 1);
			string_lower(versionbits);
			versionmask = strtoul(versionbits, NULL, 16);
		}
		else if (strstr(g_stratum_algo, "phi")) {
			// lux optional field, smart contral root hashes (not mandatory on shares submit)
			strncpy(extra, json_params->u.array.values[5]->u.string.ptr, 128);
			string_lower(extra);
		} else {
			// heavycoin vote
			strncpy(vote, json_params->u.array.values[5]->u.string.ptr, 7);
			string_lower(vote);
		}
	}

	if (g_debuglog_hash) {
		debuglog("submit %s (uid %d) %d, %s, t=%s, n=%s, extra=%s\n", client->sock->ip, client->userid,
			jobid, extranonce2, ntime, nonce, extra);
	}

	YAAMP_JOB *job = (YAAMP_JOB *)object_find(&g_list_job, jobid, true);
	if(!job)
	{
		client_submit_error(client, NULL, 21, "Invalid job id", extranonce2, ntime, nonce);
		return true;
	}

	// job replaced by a new block: answered as accepted, but not counted
	if(job->deleted)
	{
		client_log_submit(client, "stale job, ignored");
		client_send_result(client, "true");
		object_unlock(job);

		return true;
	}

	bool is_decred = job->coind && !strcmp("DCR", job->coind->rpcencoding);

	YAAMP_JOB_TEMPLATE *templ = job->templ;

	if (is_equihash) {
		if (strlen(nonce) != YAAMP_EQUIHASH_NONCE_SIZE*2 || !ishexa(nonce, YAAMP_EQUIHASH_NONCE_SIZE*2)) {
			client_submit_error(client, job, 20, "Invalid nonce size", extranonce2, ntime, nonce);
			return true;
		}
	}
	else {
		if(strlen(nonce) != YAAMP_NONCE_SIZE*2 || !ishexa(nonce, YAAMP_NONCE_SIZE*2)) {
			client_submit_error(client, job, 20, "Invalid nonce size", extranonce2, ntime, nonce);
			return true;
		}
	}

	if(strcmp(ntime, templ->ntime))
	{
		if (!ishexa(ntime, 8)) {
			client_submit_error(client, job, 23, "Invalid ntime", extranonce2, ntime, nonce);
			return true;
		}
		// dont allow algos permutations change over time (can lead to different speeds)
		if (!g_allow_rolltime) {
			client_submit_error(client, job, 23, "Invalid ntime (rolling not allowed)", extranonce2, ntime, nonce);
			return true;
		}
		// Odo: ntime picks the cipher; keep shares in the epoch of their job
		if (!strcmp(g_stratum_algo, "odo") && strtoul(ntime, NULL, 16) / ODO_SHAPECHANGE_INTERVAL
				!= strtoul(templ->ntime, NULL, 16) / ODO_SHAPECHANGE_INTERVAL) {
			client_submit_error(client, job, 23, "Invalid ntime (odo epoch)", extranonce2, ntime, nonce);
			return true;
		}
	}

	// Verus: the solution is the node's template, zero padded, with the miner's
	// nonce in its last 15 bytes; that tail is the share's key, in extranonce2
	if (is_verus)
	{
		const int sol_hex = 2 * (3 + 1344), tail_hex = 2 * 15;
		size_t tmpl_len = strlen(templ->verus_solution);
		if (strlen(equihash_solution) != sol_hex || strncmp(equihash_solution, "fd4005", 6) ||
			!ishexa(equihash_solution, sol_hex) || !tmpl_len ||
			strncmp(equihash_solution + 6, templ->verus_solution, tmpl_len))
		{
			client_submit_error(client, job, 20, "Invalid solution", extranonce2, ntime, nonce);
			return true;
		}
		memcpy(extranonce2, equihash_solution + sol_hex - tail_hex, tail_hex);
		extranonce2[tail_hex] = 0;
		// PBaaS (solution version > 6): the pool nonce must be in the tail
		char version_hex[9];
		unsigned char sol_version[4];
		memcpy(version_hex, equihash_solution + 6, 8);
		version_hex[8] = 0;
		binlify(sol_version, version_hex);
		uint32_t version = sol_version[0] | (sol_version[1] << 8) | (sol_version[2] << 16) | ((uint32_t) sol_version[3] << 24);
		if (version > 6 && !strstr(extranonce2, client->extranonce1))
		{
			client_submit_error(client, job, 20, "Invalid solution, pool nonce missing", extranonce2, ntime, nonce);
			return true;
		}
		// every client hashes the same template: a share counts once per job
		if (share_find(job->id, extranonce2, ntime, nonce, NULL))
		{
			client_submit_error(client, job, 22, "Duplicate share", extranonce2, ntime, nonce);
			return true;
		}
	}

	YAAMP_SHARE *share = share_find(job->id, extranonce2, ntime, nonce, client->extranonce1);
	if(share)
	{
		client_submit_error(client, job, 22, "Duplicate share", extranonce2, ntime, nonce);
		return true;
	}

	if ((!is_equihash) && (strlen(extranonce2) != client->extranonce2size*2))
	{
		client_submit_error(client, job, 24, "Invalid extranonce2 size", extranonce2, ntime, nonce);
		return true;
	}

	if((!is_equihash) && (!ishexa(extranonce2, client->extranonce2size*2))) {
		client_submit_error(client, job, 27, "Invalid nonce2", extranonce2, ntime, nonce);
		return true;
	}

	///////////////////////////////////////////////////////////////////////////////////////////

	YAAMP_JOB_VALUES submitvalues;
	memset(&submitvalues, 0, sizeof(submitvalues));

	if(is_decred)
		build_submit_values_decred(&submitvalues, templ, client->extranonce1, extranonce2, ntime, nonce, vote, true);
	else if (is_equihash)
		build_submit_values_equihash(&submitvalues, templ, client->extranonce1, ntime, nonce, equihash_solution);
	else {
		if (!build_submit_values(&submitvalues, templ, client->extranonce1, extranonce2, ntime, nonce, versionmask))
		{
			client_submit_error(client, job, 20, "RandomX verification error", extranonce2, ntime, nonce);
			return true;
		}
		if (is_homescrypt && !homescrypt_uses_header_notify(client))
			homescrypt_standard_header(&submitvalues, templ, ntime, nonce);
	}

	if (templ->height && !strcmp(g_current_algo->name,"lyra2z")) {
		lyra2z_height = templ->height;
	}

	uint64_t hash_int = 0;
	if (is_equihash) {
		hash_int = get_equihash_difficulty(&(submitvalues.hash_bin[0]));
	}
	else {
		hash_int = get_hash_difficulty(&(submitvalues.hash_bin[0]));
	}

	// hash_int divided by 0x10000 to match user_target scaling
	uint64_t hash_int_scaled = hash_int / 0x10000;
	client->submit_share_diff = target_to_diff(hash_int);

	client->share_difficulty = client_share_difficulty(client, job, jobgen);
	uint64_t user_target = share_to_target(client->share_difficulty) * g_current_algo->diff_multiplier;
	uint64_t coin_target = decode_compact(templ->nbits, (is_equihash)? 19 : 25);

if (g_debuglog_hash) {
        char full_hash_hex[65] = {0};
        hexlify(full_hash_hex, submitvalues.hash_bin, 32);
        debuglog("hashall %s\n", full_hash_hex);
        debuglog("hasc %016lx \n", hash_int_scaled);
        debuglog("shar %016lx \n", user_target);
        debuglog("hash %016lx \n", hash_int);
        debuglog("coin %016lx \n", coin_target);
}

	// HomeScrypt miners derive their share target from yiimp's 64-bit slice
	// at bytes 22..29. Requiring the full 256-bit digest here would use a
	// different, independent slice (bytes 29..31) and reject valid shares.
	// The legacy coin-target fallback is disabled for HomeScrypt: with the
	// corrected gpuminer header it is no longer needed for legitimate coin
	// difficulty shares, and it previously accepted unrelated miner hashes.
	bool share_ok = (hash_int_scaled <= user_target || hash_int <= coin_target);
	if (is_homescrypt)
		share_ok = (hash_int_scaled <= user_target);

	// gpuminer is xmrig-derived: mining.set_difficulty is interpreted against
	// Lumenite's full 256-bit block powlimit, so validate its shares against
	// the same full digest and convert the result back to yiimp's share scale.
	double gpuminer_share_diff = 0;
	bool is_gpuminer = (is_homescrypt && homescrypt_uses_gpuminer_job(client));
	if (is_gpuminer)
	{
		uint256 hash256;
		memcpy(hash256.begin(), submitvalues.hash_bin, 32);
		double hash_double = UintToArith256(hash256).getdouble();
		arith_uint256 share_base;
		share_base.SetHex("0000ffff0000000000000000000000000000000000000000000000000000");
		gpuminer_share_diff = share_base.getdouble() / hash_double;
		double full_target = share_base.getdouble() / client->difficulty_actual;
		share_ok = (hash_double <= full_target);
	}

	if(!share_ok)
	{
		client_submit_error(client, job, 26, "Low difficulty share", extranonce2, ntime, nonce);
		return true;
	}

	if ((is_equihash) && !is_verus && (!verifyEH((char*)submitvalues.header_bin, (char*)submitvalues.solution_bin, g_equihash_wn, g_equihash_wk, job->coind->personalization))) {
		if (g_debuglog_hash) {
			debuglog("headerhex %s \n", submitvalues.header);
			debuglog("solution_hex %s \n", submitvalues.solution_hex);
			debuglog("g_equihash_wn %i g_equihash_wk %i \n", g_equihash_wn, g_equihash_wk);
			debuglog("personalization %s \n", job->coind->personalization);
		}
		client_submit_error(client, job, 25, "Invalid solution", extranonce2, ntime, nonce);
		return true;
	}

	if(job->coind)
		client_do_submit(client, job, &submitvalues, extranonce2, ntime, nonce, vote, versionmask);
	else
		remote_submit(client, job, &submitvalues, extranonce2, ntime, nonce);

	client_send_result(client, "true");
	client->submit_bad = 0;
	client->shares++;
	if (client->shares <= 200 && (client->shares % 50) == 0) {
		// 4 records are enough per miner
		if (!client_ask_stats(client)) client->stats = false;
	}

	double share_diff = target_to_diff(hash_int);
	if (is_gpuminer) share_diff = gpuminer_share_diff;
	double share_diff_coin = target_to_diff_coin(hash_int, job->coind->powlimit_bits - ((is_equihash)? 0 : 16));

//	if (g_current_algo->diff_multiplier != 0) {
//		share_diff = share_diff / g_current_algo->diff_multiplier;
//	}

	if (g_debuglog_hash) {
		// only log a few...
		if (hash_int_scaled  < (user_target / 16))
			debuglog("submit %s (uid %d) %d, %s, %s, %s, %.3f/%.3f (coin %.3f)\n", client->sock->ip, client->userid,
				jobid, extranonce2, ntime, nonce, share_diff, client->difficulty_actual, share_diff_coin);
	}

	share_add(client, job, true, extranonce2, ntime, nonce, share_diff, 0, job->templ->height);
	client_log_submit(client, "accepted");
	client_record_difficulty(client);
	client_vardiff_share(client, job, jobgen);

	object_unlock(job);

	return true;
}
