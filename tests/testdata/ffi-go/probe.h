typedef int (*probe_callback)(int value);
int myphp_ext_probe(int value, probe_callback callback);
