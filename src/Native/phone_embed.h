// One Embed request per app. app.php registers the backend and returns to the OS.
// Never resume a PHP stack across native callbacks. Each entry has its own bailout
// target; only PHP Fibers may survive a turn. No eval or FFI trampoline per frame.
#ifndef MYPHP_PHONE_EMBED_H
#define MYPHP_PHONE_EMBED_H
#include <Zend/zend_exceptions.h>

// PHP resource ids are not OS descriptors. Borrow the select fd from the live
// stream just as stream_select does. Ownership stays with the PHP stream.
static int phone_stream_fd(int id) {
    zval *value = zend_hash_index_find(&EG(regular_list), id);
    if (!value || Z_TYPE_P(value) != IS_RESOURCE) return -1;
    zend_resource *resource = Z_RES_P(value);
    if (resource->type != php_file_le_stream() && resource->type != php_file_le_pstream()) return -1;
    php_stream *stream = resource->ptr;
    int fd = -1;
    if (!stream || php_stream_cast(stream, PHP_STREAM_AS_FD_FOR_SELECT | PHP_STREAM_CAST_INTERNAL,
                                   (void **)&fd, 0) != SUCCESS) return -1;
    return fd;
}

static zend_function *phone_callback;
static int phone_busy;
static void phone_schedule(int64_t delay_ns);
static void phone_shutdown(void);
static void phone_wake(void);

// Pass the native tick through unchanged (Android ns, iOS ms), or the task token.
static void phone_turn(int64_t tick, int socket_fd) {
    if (!phone_callback) return;
    if (phone_busy) {
        phone_wake();
        return;
    }
    phone_busy = 1;
    volatile int64_t delay = -2;
    zend_first_try {
        zval args[2], result;
        ZVAL_LONG(&args[0], tick);
        ZVAL_LONG(&args[1], socket_fd);
        ZVAL_UNDEF(&result);
        zend_call_known_function(phone_callback, NULL, phone_callback->common.scope, &result, 2, args, NULL);
        if (EG(exception)) zend_exception_error(EG(exception), E_ERROR);
        if (Z_TYPE(result) == IS_LONG) delay = Z_LVAL(result);
        zval_ptr_dtor(&result);
    } zend_catch {
        php_embed_module.log_message("MyPHP: bailout during UI callback", 0);
    } zend_end_try();
    phone_busy = 0;
    if (delay == -3) return; // same absolute deadline, still armed
    if (delay < -1) {
        phone_callback = NULL;
        phone_shutdown();
    } else {
        phone_schedule(delay);
    }
}

static void phone_started(void) {
    zend_class_entry *ce = zend_hash_str_find_ptr(EG(class_table), ZEND_STRL("myphp\\platform\\phonehost"));
    if (ce) phone_callback = zend_hash_str_find_ptr(&ce->function_table, ZEND_STRL("turn"));
    if (phone_callback) phone_wake();
    else phone_shutdown(); // app.php ended without App::run()
}
#endif
