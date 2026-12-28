// Optional developer CLI probe, never linked into or bundled with an application.
// Use the running host PHP's installed Zend Observer headers, not layout offsets.
#include <php.h>
#include <Zend/zend_observer.h>
#include <time.h>

#ifdef ZTS
#error "CPU replay requires an NTS CLI build"
#endif

#define MAX_SAMPLES 128
#define MAX_DEPTH 16
#define INTERVAL_NS 1000000

typedef struct {
    zend_string *name, *scope, *file;
    uint32_t line;
} Site;

typedef struct {
    Site frames[MAX_DEPTH];
    unsigned depth;
    bool truncated;
    uint64_t gap;
} Sample;

static Sample samples[MAX_SAMPLES];
static unsigned limit, taken;
static bool locations;
static uint64_t last;

static uint64_t cpu_time(void)
{
    struct timespec t;
    if (clock_gettime(CLOCK_THREAD_CPUTIME_ID, &t) != 0) return 0;
    return (uint64_t)t.tv_sec * 1000000000 + t.tv_nsec;
}

// A VM boundary, not an asynchronous interrupt. A long loop may produce just one observation.
static void observe(zend_execute_data *frame)
{
    if (taken >= limit || !frame) return;
    uint64_t now = cpu_time();
    if (now <= last || now - last < INTERVAL_NS) return;

    Sample *s = &samples[taken];
    for (; frame; frame = frame->prev_execute_data) {
        zend_function *fn = frame->func;
        if (!fn || fn->type != ZEND_USER_FUNCTION) continue;
        if (s->depth == MAX_DEPTH) {
            s->truncated = true;
            break;
        }
        Site *site = &s->frames[s->depth++];
        if (fn->common.fn_flags & ZEND_ACC_CLOSURE) {
            site->name = zend_string_init("{closure}", sizeof("{closure}") - 1, 0);
        } else if (fn->common.function_name) {
            site->name = zend_string_copy(fn->common.function_name);
            if (fn->common.scope) site->scope = zend_string_copy(fn->common.scope->name);
        }
        if (locations && fn->op_array.filename) site->file = zend_string_copy(fn->op_array.filename);
        site->line = fn->op_array.line_start;
    }
    if (s->depth) {
        s->gap = now - last;
        taken++;
        last = now;
    }
}

static void enter(zend_execute_data *ex)
{
    // Time before entry cannot belong to the body that is about to start.
    observe(ex->prev_execute_data);
}

static void leave(zend_execute_data *ex, zval *result)
{
    observe(ex);
}

static zend_observer_fcall_handlers handlers(zend_execute_data *ex)
{
    if (ex->func->type != ZEND_USER_FUNCTION) return (zend_observer_fcall_handlers){NULL, NULL};
    return (zend_observer_fcall_handlers){enter, leave};
}

static void switched(zend_fiber_context *from, zend_fiber_context *to)
{
    if (taken < limit) last = cpu_time(); // never carry another Fiber's CPU interval into a new stack
}

static void clear_samples(void)
{
    limit = 0;
    for (unsigned i = 0; i < taken; i++) {
        for (unsigned j = 0; j < samples[i].depth; j++) {
            Site *site = &samples[i].frames[j];
            if (site->name) zend_string_release(site->name);
            if (site->scope) zend_string_release(site->scope);
            if (site->file) zend_string_release(site->file);
        }
        samples[i] = (Sample){0};
    }
    taken = 0;
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_start, 0, 2, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, count, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, include_locations, _IS_BOOL, 0)
ZEND_END_ARG_INFO()
ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_take, 0, 0, IS_ARRAY, 0)
ZEND_END_ARG_INFO()

PHP_FUNCTION(myphp_cpu_start)
{
    zend_long count;
    bool include_locations;
    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_LONG(count)
        Z_PARAM_BOOL(include_locations)
    ZEND_PARSE_PARAMETERS_END();
    if (limit || count < 1 || count > MAX_SAMPLES || !(last = cpu_time())) RETURN_FALSE;
    locations = include_locations;
    limit = count;
    RETURN_TRUE;
}

PHP_FUNCTION(myphp_cpu_take)
{
    ZEND_PARSE_PARAMETERS_NONE();
    limit = 0;
    array_init(return_value);
    for (unsigned i = 0; i < taken; i++) {
        Sample *s = &samples[i];
        zval row, frames;
        array_init(&row);
        array_init(&frames);
        for (unsigned j = s->depth; j > 0; j--) {
            Site *site = &s->frames[j - 1];
            zval f;
            array_init(&f);
            if (site->name) add_assoc_str(&f, "name", zend_string_copy(site->name));
            if (site->scope) add_assoc_str(&f, "scope", zend_string_copy(site->scope));
            if (site->file) add_assoc_str(&f, "file", zend_string_copy(site->file));
            add_assoc_long(&f, "line", site->line);
            add_next_index_zval(&frames, &f);
        }
        add_assoc_zval(&row, "stack", &frames);
        add_assoc_long(&row, "gapNs", s->gap);
        add_assoc_bool(&row, "truncated", s->truncated);
        add_next_index_zval(return_value, &row);
    }
    clear_samples();
}

static const zend_function_entry functions[] = {
    PHP_FE(myphp_cpu_start, arginfo_start)
    PHP_FE(myphp_cpu_take, arginfo_take)
    PHP_FE_END
};

PHP_MINIT_FUNCTION(myphp_cpu)
{
    zend_observer_fcall_register(handlers);
    zend_observer_fiber_switch_register(switched);
    return SUCCESS;
}

PHP_RSHUTDOWN_FUNCTION(myphp_cpu)
{
    clear_samples();
    return SUCCESS;
}

zend_module_entry myphp_cpu_module_entry = {
    STANDARD_MODULE_HEADER, "myphp_cpu", functions, PHP_MINIT(myphp_cpu),
    NULL, NULL, PHP_RSHUTDOWN(myphp_cpu), NULL, "1", STANDARD_MODULE_PROPERTIES
};
ZEND_GET_MODULE(myphp_cpu)
