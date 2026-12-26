// One explicitly retained prefix per named WebKit partition. No URL, ETag,
// request headers, suggested name or opaque WebKit resume data on disk.
#import <CommonCrypto/CommonDigest.h>
#import <sys/stat.h>
#import <fcntl.h>
#import <unistd.h>

typedef struct {
    uint64_t total;
    int64_t created;
    unsigned char target[CC_SHA256_DIGEST_LENGTH];
    unsigned char response[CC_SHA256_DIGEST_LENGTH];
    unsigned char checksum[CC_SHA256_DIGEST_LENGTH];
} WebCheckpoint;

static NSURL *web_checkpoint_url(NSUUID *identifier) {
    if (!identifier) return nil;
    NSURL *cache = [NSFileManager.defaultManager URLsForDirectory:NSCachesDirectory inDomains:NSUserDomainMask].firstObject;
    return [cache URLByAppendingPathComponent:[@"myphp-web-part-v1-" stringByAppendingString:identifier.UUIDString]];
}

static BOOL web_checkpoint_clear(NSUUID *identifier) {
    NSURL *url = web_checkpoint_url(identifier);
    return url && (!unlink(url.fileSystemRepresentation) || errno == ENOENT);
}

static void web_checkpoint_digest(NSString *string, unsigned char *out) {
    NSData *data = [string dataUsingEncoding:NSUTF8StringEncoding];
    CC_SHA256(data.bytes, (CC_LONG)data.length, out);
}

static void web_response_digest(NSString *mime, NSString *etag, unsigned char *out) {
    web_checkpoint_digest([NSString stringWithFormat:@"%@\n%@", mime, etag], out);
}

// Utility queue only. Hash the metadata as well as the prefix. No file
// paths come from disk; the app sandbox is the trust boundary.
static BOOL web_checkpoint_io(int fd, off_t bytes, WebCheckpoint record, BOOL save) {
    CC_SHA256_CTX ctx;
    CC_SHA256_Init(&ctx);
    CC_SHA256_Update(&ctx, &record, offsetof(WebCheckpoint, checksum));
    unsigned char buffer[65536], digest[CC_SHA256_DIGEST_LENGTH];
    off_t position = 0;
    while (position < bytes) {
        ssize_t n = pread(fd, buffer, MIN(bytes-position, (off_t)sizeof(buffer)), position);
        if (n <= 0) return NO;
        CC_SHA256_Update(&ctx, buffer, (CC_LONG)n);
        position += n;
    }
    CC_SHA256_Final(digest, &ctx);
    if (!save)
        return !memcmp(digest, record.checksum, sizeof(digest)) && !ftruncate(fd, bytes);
    memcpy(record.checksum, digest, sizeof(digest));
    return pwrite(fd, &record, sizeof(record), bytes) == sizeof(record) && !fsync(fd);
}

static int web_checkpoint_open(NSURL *url, off_t *offset, WebCheckpoint *record, uint64_t limit) {
    int fd = open(url.fileSystemRepresentation, O_RDWR | O_NOFOLLOW | O_NONBLOCK);
    if (fd < 0) return -1;
    struct stat info;
    int64_t now = (int64_t)NSDate.date.timeIntervalSince1970;
    if (!fstat(fd, &info) && S_ISREG(info.st_mode) && info.st_nlink == 1 && info.st_size > (off_t)sizeof(*record)) {
        *offset = info.st_size - sizeof(*record);
        if (pread(fd, record, sizeof(*record), *offset) == sizeof(*record)
            && record->created <= now && record->created > now - 86400
            && record->total > (uint64_t)*offset && record->total <= limit) return fd;
    }
    close(fd);
    unlink(url.fileSystemRepresentation);
    return -1;
}
