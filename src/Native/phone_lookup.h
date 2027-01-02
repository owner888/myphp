// A host's addresses, looked up by the system beside the UI thread. PHP's stream_socket_client() calls getaddrinfo()
// where it is, which on a phone is the thread of the UI, for as long as the network takes. MyPHP\Native\HostLookup has
// the system look the name up here first: it remembers the answer, and PHP's own call returns at once.
// The launcher has phone_wake_ui(), which any thread may call.
#ifndef MYPHP_PHONE_LOOKUP_H
#define MYPHP_PHONE_LOOKUP_H
#include <netdb.h>
#include <pthread.h>
#include <stdatomic.h>
#include <stdlib.h>
#include <string.h>
#include <sys/socket.h>

enum { LOOKUP_RUNS, LOOKUP_DONE, LOOKUP_LEFT }; // left: PHP waits no more, and the thread frees the job

typedef struct {
    atomic_int state;
    int error; // getaddrinfo()'s
    char host[256];
} myphp_lookup;

static void phone_wake_ui(void);

static void *myphp_look_up(void *arg) {
    myphp_lookup *job = arg;
    struct addrinfo hints = {.ai_family = AF_UNSPEC, .ai_socktype = SOCK_STREAM}, *found = NULL; // what PHP asks for
    job->error = getaddrinfo(job->host, NULL, &hints, &found);
    if (found) freeaddrinfo(found);
    int runs = LOOKUP_RUNS;
    if (atomic_compare_exchange_strong(&job->state, &runs, LOOKUP_DONE)) phone_wake_ui();
    else free(job);
    return NULL;
}

// NULL when it cannot be looked up here.
myphp_lookup *myphp_lookup_start(const char *host) {
    myphp_lookup *job = strlen(host) < sizeof job->host ? calloc(1, sizeof *job) : NULL;
    if (!job) return NULL;
    strcpy(job->host, host);
    pthread_attr_t attr;
    pthread_t thread;
    pthread_attr_init(&attr);
    pthread_attr_setdetachstate(&attr, PTHREAD_CREATE_DETACHED);
    int refused = pthread_create(&thread, &attr, myphp_look_up, job);
    pthread_attr_destroy(&attr);
    if (refused) {
        free(job);
        return NULL;
    }
    return job;
}

int myphp_lookup_done(myphp_lookup *job) { return atomic_load(&job->state) == LOOKUP_DONE; }

// Of one that is done: why the host has no address, or NULL.
const char *myphp_lookup_error(myphp_lookup *job) { return job->error ? gai_strerror(job->error) : NULL; }

void myphp_lookup_free(myphp_lookup *job) {
    int runs = LOOKUP_RUNS;
    if (!atomic_compare_exchange_strong(&job->state, &runs, LOOKUP_LEFT)) free(job);
}
#endif
