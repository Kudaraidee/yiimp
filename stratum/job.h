#include <memory>

struct NEB_JOB;
struct ethash_epoch_context;
#define MAX_AUXS	32

class YAAMP_REMOTE;
class YAAMP_COIND;
class YAAMP_COIND_AUX;

#define JOB_STATUS_DELETE	0
#define JOB_STATUS_ACTIVE	1
#define JOB_STATUS_WAITING	2

// full coinbase hex: coinb1 + extranonces + coinb2
#define YAAMP_COINBASE_HEX	(17*1024)

struct YAAMP_JOB_VALUES
{
	char coinbase[YAAMP_COINBASE_HEX];
	char merkleroot_be[1024];

	char header[8192];
	char header_be[8192];
	unsigned char header_bin[8192];

	char xaya_header[1024];
	unsigned char xaya_header_bin[1024];

	char solution_hex[4096];
	char solution_be[4096];
	unsigned char solution_bin[4096];

	char hash_hex[1024];
	char hash_be[1024];
	unsigned char hash_bin[1024];

	// Scash block hash (SHA256d of the full 112-byte header) while hash_*
	// carries the RandomX commitment used for share difficulty.
	char block_hash_hex[1024];
	char block_hash_be[1024];
	unsigned char block_hash_bin[1024];
};

struct YAAMP_JOB_TEMPLATE
{
	int created;
	char flags[64];

	char prevhash_hex[512];
	char prevhash_be[512];

	char extradata_hex[512];
	char extradata_be[512];

	// todo: can use extra field
	char claim_hex[128];
	char claim_be[128];

	int txcount;
	char txmerkles[YAAMP_SMALLBUFSIZE];

	vector<string> txsteps;
	vector<string> txdata;

	char version[32];
	char nbits[32];
	char ntime[32];

	int height;
	int target;

	json_int_t value;

	char coinb1[8*1024];
	char coinb2[8*1024];
	char coinb1_p2wpkh[8*1024];
	char coinb2_p2wpkh[8*1024];
	bool is_p2wpkh;
	char coinforsubmitb1[4*1024];
	char coinforsubmitb2[4*1024];
	bool isbitcash;
	char *mweb;	// malloc, NULL when the template has none
	~YAAMP_JOB_TEMPLATE() { free(mweb); }

	char saplingroothash[256];
	char coinbase[YAAMP_COINBASE_HEX];
	char merkleroot[4096];

	char header[256];
	int decred_data_len;	// decred getwork data length (header + padding)

	char xaya_nbits[32];
	char xaya_header[1024];
	char xaya_coinbase[YAAMP_COINBASE_HEX];
	char xaya_merkleroothash[512];

	bool has_segwit_txs;

	bool has_filtered_txs;
	int filtered_txs_fee;

	int auxs_size;
	YAAMP_COIND_AUX *auxs[MAX_AUXS * 32];
	
	bool needpriceinfo;
	char priceinfo[1024];

	//////////////////////////////////////////////////
	uint256 header_hash;
	uint256 header_seed;
	std::shared_ptr<const ethash_epoch_context> emberpow_context;
	//////////////////////////////////////////////////

	// Scash RandomX epoch duration reported by getblocktemplate (seconds).
	uint64_t rx_epoch_duration;

	// Verus solution template and PBaaS header nonce from getblocktemplate
	char verus_solution[2 * 1344 + 1];
	char verus_nonce[65];

	// Veil sha256d header from getblocktemplate (sharpcheader, 160 hex).
	char veil_header[161];

	// Ethash / Etchash work from eth_getWork (0x-prefixed big endian hashes).
	char eth_header[80];
	char eth_seed[80];
	char eth_target[80];
	int eth_epoch;

	// Complete Zano block template; block blobs can exceed the coinbase buffers.
	string zano_blob;
	vector<uint64_t> zano_submissions;

	// NEB work-service job. Hashes are lower-case hex in NEB byte order.
	uint64_t neb_node_id;
	bool neb_clean;
	uint32_t neb_version;
	uint32_t neb_time_start;
	uint32_t neb_time_window;
	uint32_t neb_bits;
	uint32_t neb_tx_count;
	uint32_t neb_expiry;
	uint8_t neb_extranonce_size;
	char neb_target[65];
	char neb_share_target[65];
	char neb_shares_root[65];
	// Retain the exact models and node coinbase for late submits across updates.
	std::shared_ptr<const NEB_JOB> neb_job;
	vector<string> neb_branch;
};

#define YAAMP_JOB_MAXSUBIDS		200

class YAAMP_JOB: public YAAMP_OBJECT
{
public:
	bool block_found;
	char name[1024];

	int count;
	double speed;

	double maxspeed;
	double profit;

	YAAMP_COIND *coind;			// either one of them
	YAAMP_REMOTE *remote;
	YAAMP_JOB_TEMPLATE *templ;

	int status;
	time_t jobage;
	time_t deleted_at;

	bool remote_subids[YAAMP_JOB_MAXSUBIDS];
};

inline void job_delete(YAAMP_OBJECT *object)
{
	YAAMP_JOB *job = (YAAMP_JOB *)object;
	if (!job) return;
	if (job->templ) {
		for(int i=0; i<job->templ->auxs_size; i++) {
			if (job->templ->auxs[i]) {
				free(job->templ->auxs[i]); job->templ->auxs[i] = NULL;
			}
		}

		if (job->templ->txcount) {
			job->templ->txsteps.clear();
			job->templ->txdata.clear();
		}
	}
	if (job->templ) delete job->templ;
	delete job;
}

/////////////////////////////////////////////////////////////////////////////////////////////

int job_get_jobid();

void job_sort();
void job_relock_clients(int jobid_old, int jobid_new);
void job_unlock_clients(YAAMP_JOB *job=NULL);
void job_assign_locked_clients(YAAMP_JOB *job);

bool job_can_mine(YAAMP_JOB *job);
void job_reset_clients(YAAMP_JOB *job=NULL);
bool job_has_free_client();
void job_check_status();
void job_prune();

//YAAMP_JOB_TEMPLATE *job_create_template(YAAMP_COIND *coind);
//void job_create_last(YAAMP_COIND *coind, bool force=false);

/////////////////////////

void job_send_jobid(YAAMP_CLIENT *client, int jobid);
void job_send_last(YAAMP_CLIENT *client);
void job_resend(YAAMP_CLIENT *client, YAAMP_JOB *job, int gen);
void job_notify_id(char *out, YAAMP_JOB *job, int gen);
void job_broadcast(YAAMP_JOB *job);

// Choose a job for an Ethash/Etchash client, honouring mc=SYMBOL pinning.
YAAMP_JOB *job_get_last_for_ethash(YAAMP_CLIENT *client);

/////////////////////////

void *job_thread(void *p);
void job_signal();
void job_update();
void job_init();
void job_log_statistic();

void coinbase_create(YAAMP_COIND *coind, YAAMP_JOB_TEMPLATE *templ, json_value *json_result);

vector<string> coind_aux_hashlist(YAAMP_COIND_AUX **auxs, int size);
vector<string> coind_aux_merkle_branch(YAAMP_COIND_AUX **auxs, int size, int index);
void coind_aux_build_auxs(YAAMP_JOB_TEMPLATE *templ);






