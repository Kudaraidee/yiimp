// Exercise the production parser, ticket verifier and job encoder against the
// v1.1.0 Python-oracle vectors. Include the implementation to reach its internals.
#include "protocol/nebhash/work.cpp"
#include <fstream>
#include <sstream>
#include <stdexcept>

static void check(bool ok, const char *message)
{
	if (!ok) throw std::runtime_error(message);
}

static string hex(const uint8_t *p, size_t n)
{
	vector<char> out(n*2+1);
	bytes_to_hex(p, n, out.data());
	return out.data();
}

static void tagged(const char *tag, uint32_t a, uint32_t b, bool pair, uint8_t key[32])
{
	vector<uint8_t> in(tag, tag + strlen(tag));
	uint8_t le[4];
	write_le32(le, a);
	in.insert(in.end(), le, le+4);
	if (pair) { write_le32(le, b); in.insert(in.end(), le, le+4); }
	neb_blake3_hash(in.data(), in.size(), key);
}

static void synthetic(int slot, int arch_id)
{
	const neb2_arch *arch = neb2_arch_get(arch_id);
	NEB_DATASET &ds = g_neb_datasets[slot];
	ds.n = 2048;
	ds.nin = arch->nin;
	ds.arch = arch_id;
	ds.record_size = ds.nin+1;
	ds.records.resize((size_t) ds.n*ds.record_size);
	vector<uint8_t> protos[2];
	for (int c = 0; c < 2; c++)
	{
		uint8_t in[16], key[32];
		memcpy(in, "neb-syn2-proto", 14);
		in[14] = arch_id; in[15] = c;
		neb_blake3_hash(in, sizeof(in), key);
		protos[c].resize(ds.nin);
		chacha8_stream(key, protos[c].data(), ds.nin);
		for (size_t p = 0; p < ds.nin; p++) protos[c][p] &= 7;
	}
	for (uint32_t i = 0; i < ds.n; i++)
	{
		uint8_t in[20], key[32];
		memcpy(in, "neb-syn2-sample", 15);
		in[15] = arch_id; write_le32(in+16, i);
		neb_blake3_hash(in, sizeof(in), key);
		uint8_t *rec = ds.records.data() + (size_t) i*ds.record_size;
		chacha8_stream(key, rec, ds.nin);
		for (size_t p = 0; p < ds.nin; p++)
			rec[p] = std::max(0, std::min(7, protos[i%2][p] + (rec[p]&3) - 1));
		rec[ds.nin] = i%2;
	}
}

static shared_ptr<NEB_MODEL> make_model(int slot, int state)
{
	shared_ptr<NEB_MODEL> m(new NEB_MODEL());
	m->slot = slot;
	m->arch = g_neb_datasets[slot].arch;
	m->model.reset(new neb2_model);
	uint8_t seed[32];
	tagged("neb-combined-seed", slot, 0, false, seed);
	check(neb2_model_init(m->arch, seed, m->model.get()) == 0, "model init");
	const neb2_arch *arch = neb2_arch_get(m->arch);
	if (state)
	{
		vector<int32_t> sum(arch->nweights);
		vector<int32_t> gradient(arch->nweights);
		neb2_dataset ds = {g_neb_datasets[slot].n, neb2_dataset_get, &g_neb_datasets[slot]};
		for (uint32_t j = 0; j < 32; j++)
		{
			uint8_t key[32], digest[32], ticket[32];
			tagged("neb-combined-step", slot, j, true, key);
			check(neb2_share_eval(m->model.get(), &ds, key, gradient.data(), digest,
				ticket, NULL, NULL) == 0, "training share");
			for (int k = 0; k < arch->nweights; k++) sum[k] += gradient[k];
		}
		neb2_model_apply(m->model.get(), sum.data());
	}
	uint8_t residual[32];
	neb2_model_hashes(m->model.get(), m->hash, residual);
	vector<uint8_t> packed(arch->nweights/2);
	for (size_t i = 0; i < packed.size(); i++)
		packed[i] = (m->model->w[2*i]&15) | ((m->model->w[2*i+1]&15)<<4);
	m->packed_hex = hex(packed.data(), packed.size());
	return m;
}

static void vectors(const char *path)
{
	std::ifstream file(path);
	check(file.good(), "open oracle vectors");
	string line;
	std::getline(file, line);
	check(line == "neb-combined-ticket-vectors 1", "vector format");
	shared_ptr<NEB_MODEL> models[2][2];
	for (int state = 0; state < 2; state++)
		for (int slot = 0; slot < 2; slot++) models[state][slot] = make_model(slot, state);
	int count = 0;
	while (std::getline(file, line))
	{
		std::istringstream row(line);
		string kind;
		int state, j;
		check(bool(row >> kind >> state >> j), "vector row");
		check(state >= 0 && state < 2, "vector state");
		if (kind == "model")
		{
			int arch;
			string weights, residual;
			row >> arch >> weights >> residual;
			uint8_t wh[32], rh[32];
			neb2_model_hashes(models[state][j]->model.get(), wh, rh);
			check(arch == models[state][j]->arch && hex(wh,32) == weights && hex(rh,32) == residual,
				"oracle model and residual hashes");
			continue;
		}
		check(kind == "ticket", "ticket vector row");
		string keyhex, d[2], want, indices[2];
		row >> keyhex >> d[0] >> d[1] >> want >> indices[0] >> indices[1];
		uint8_t key[32], ticket[32];
		check(parse_hex_bytes(keyhex.c_str(),32,key), "key hex");
		NEB_JOB job;
		for (int s = 0; s < 2; s++)
		{
			job.models.push_back(models[state][s]);
			vector<int32_t> gradient(neb2_arch_get(models[state][s]->arch)->nweights);
			neb2_dataset ds = {g_neb_datasets[s].n, neb2_dataset_get, &g_neb_datasets[s]};
			uint8_t digest[32];
			uint32_t idx[NEB_NB];
			check(neb2_share_eval_slot(models[state][s]->model.get(), &ds, key, s,
				gradient.data(), digest, idx, NULL) == 0, "slot evaluation");
			std::ostringstream got;
			for (int k = 0; k < NEB_NB; k++) { if(k) got << ','; got << idx[k]; }
			check(hex(digest,32) == d[s] && got.str() == indices[s], "oracle digest and sample indices");
		}
		check(nebhash_evaluate_key(job,key,ticket) && hex(ticket,32) == want, "production combined ticket");
		// Single-model odd-height jobs still read segment zero.
		job.models.erase(job.models.begin());
		neb2_dataset ds = {g_neb_datasets[1].n, neb2_dataset_get, &g_neb_datasets[1]};
		vector<int32_t> gradient(NEB2_MAX_WEIGHTS);
		uint8_t digest[32], legacy[32];
		neb2_share_eval(models[state][1]->model.get(), &ds, key, gradient.data(), digest, legacy,NULL,NULL);
		check(nebhash_evaluate_key(job,key,ticket) && !memcmp(ticket,legacy,32), "legacy odd-height ticket");
		count++;
	}
	check(count == 16, "all oracle tickets tested");
	puts("PASS 4 model states, 16 combined tickets, digests, indices and legacy tickets");
}

static vector<uint8_t> job_frame(uint32_t height)
{
	vector<uint8_t> out(8,0);
	out[0] = 1; out.push_back(1);
	auto u32 = [&out](uint32_t n) { uint8_t le[4]; write_le32(le,n); out.insert(out.end(),le,le+4); };
	u32(1); out.insert(out.end(),32,0); // version, parent
	u32(1795010400); u32(3600); u32(0xc7b38c00);
	out.insert(out.end(),64,0xff); // targets
	// The node's coinbase prefix includes a model-state commitment. Keep it intact.
	out.push_back(36); out.insert(out.end(),36,0xab);
	out.push_back(0); out.push_back(16); out.push_back(0); // suffix, extranonce, branch
	u32(1); out.insert(out.end(),32,0); u32(height); u32(2000000000);
	return out;
}

static void protocol()
{
	vector<shared_ptr<NEB_MODEL> > pending;
	bool have_parent = false;
	uint8_t parent[32] = {};
	auto send_model = [&](int slot) {
		shared_ptr<NEB_MODEL> m = make_model(slot,0);
		vector<uint8_t> frame(33 + m->packed_hex.size()/2);
		frame[0] = slot; memcpy(frame.data()+1,m->hash,32);
		check(parse_hex_bytes(m->packed_hex.c_str(),frame.size()-33,frame.data()+33), "packed weights");
		check(nebhash_handle_node_frame(NEB_MSG_MODEL,frame.data(),frame.size(),pending,have_parent,parent), "model frame");
	};
	auto send_job = [&](uint32_t height) {
		vector<uint8_t> frame = job_frame(height);
		return nebhash_handle_node_frame(NEB_MSG_JOB,frame.data(),frame.size(),pending,have_parent,parent);
	};
	send_model(1);
	check(send_job(30419), "legacy job");
	shared_ptr<const NEB_JOB> old = g_neb_current;
	send_model(0); send_model(1);
	check(send_job(30420), "activation job");
	check(pending.empty() && g_neb_current->models.size() == 2 && old->models.size() == 1,
		"fresh frame groups and retained old job");
	check(!send_job(30421), "job without fresh models refused");
	YAAMP_JOB_TEMPLATE templ = {};
	templ.neb_job = g_neb_current;
	templ.height = 30420;
	bytes_to_hex(g_neb_current->share_target,32,templ.neb_share_target);
	YAAMP_JOB job;
	job.templ = &templ;
	int socks[2];
	check(socketpair(AF_UNIX,SOCK_STREAM,0,socks) == 0, "notification socket");
	YAAMP_SOCKET wire = {};
	wire.sock = socks[0];
	YAAMP_CLIENT client = {};
	client.sock = &wire;
	client.neb_first_job = true;
	string encoded = nebhash_job_mining_notify(&job,&client);
	check(!encoded.empty(), "combined job encoded with model pushes");
	char messages[100000];
	ssize_t bytes = recv(socks[1],messages,sizeof(messages),MSG_DONTWAIT);
	check(bytes > 0, "model pushes received");
	std::istringstream pushes(string(messages,(size_t)bytes));
	string push;
	int model_count = 0, position = 0;
	while (std::getline(pushes,push))
	{
		json_value *msg = json_parse(push.c_str(),push.size());
		check(msg != NULL, "model push valid JSON");
		string method = json_get_string(msg,"method");
		if (position++ == 0) check(method == "mining.set_target", "target before models");
		else {
			check(method == "mining.set_model", "each model precedes notify");
			json_value *params = json_get_object(msg,"params");
			check(params->u.array.values[0]->u.integer == model_count, "model push slot order");
			check(string(params->u.array.values[1]->u.string.ptr) ==
				hex(g_neb_current->models[model_count]->hash,32), "model push hash");
			model_count++;
		}
		json_value_free(msg);
	}
	check(model_count == 2, "both model pushes");
	nebhash_job_mining_notify(&job,&client);
	check(recv(socks[1],messages,sizeof(messages),MSG_DONTWAIT) == -1 &&
		(errno == EAGAIN || errno == EWOULDBLOCK), "cached models not resent");
	close(socks[0]); close(socks[1]);
	auto notify = [&]() {
		string out = nebhash_job_mining_notify(&job,NULL);
		json_value *json = json_parse(out.c_str(),out.size());
		check(json != NULL, "valid notification JSON");
		return json;
	};
	json_value *json = notify();
	json_value *body = json_get_object(json,"params")->u.array.values[0];
	check(json_get_object(body,"slots")->u.array.length == 2 &&
		json_get_object(body,"weights_hashes")->u.array.length == 2 &&
		!json_get_object(body,"slot") && !json_get_object(body,"weights_hash"), "combined notification fields");
	json_value_free(json);
	templ.neb_job = old;
	json = notify();
	body = json_get_object(json,"params")->u.array.values[0];
	check(json_get_int(body,"slot") == 1 && json_get_string(body,"weights_hash") &&
		!json_get_object(body,"slots") && !json_get_object(body,"weights_hashes"), "legacy notification fields");
	json_value_free(json);
	uint8_t header[80], nonce[16] = {};
	nebhash_build_header(*g_neb_current,nonce,16,1795010400,0,header);
	NEB_JOB altered = *g_neb_current;
	altered.coinbase_prefix[4] ^= 1;
	uint8_t changed[80];
	nebhash_build_header(altered,nonce,16,1795010400,0,changed);
	check(memcmp(header+36,changed+36,32) != 0, "node commitment covered by header");
	// A reconnect starts a fresh frame group even when a cached job exists.
	pending.clear(); have_parent = false;
	check(!send_job(30420), "reconnect cannot reuse cached models");
	puts("PASS activation frame groups, notifications, model snapshots and coinbase commitment");
}

int main(int argc, char **argv)
{
	try {
		g_neb_dataset_count = 2;
		synthetic(0,NEB2_KEP1); synthetic(1,NEB2_RET2);
		vectors(argc > 1 ? argv[1] : "../protocol/nebhash/tests/combined-ticket.txt");
		protocol();
		return 0;
	} catch (const std::exception &e) { fprintf(stderr,"FAIL %s\n",e.what()); return 1; }
}
