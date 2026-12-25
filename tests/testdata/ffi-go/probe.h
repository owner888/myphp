typedef int (*probe_callback)(int value);
#ifdef _WIN32
__declspec(dllexport)
#endif
int myphp_ext_probe(int value, probe_callback callback);
