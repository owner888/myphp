#!/bin/bash
set -euo pipefail

# Build PHP embed static library (libphp.a) for iOS (arm64) with ext-ffi.
# Part of myphp iOS platform toolchain.

ROOT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
source "${ROOT_DIR}/scripts/phone-build-dir.sh"
BUILD_SCRIPT="${ROOT_DIR}/scripts/${0##*/}"
# MYPHP_IOS_SDK=iphonesimulator builds the simulator's runtime (build/ios-simulator), the device's by default (build/ios)
IOS_SDK="${MYPHP_IOS_SDK:-iphoneos}"
BUILD_DIR="${PHONE_BUILD}/$([ "$IOS_SDK" = iphonesimulator ] && echo ios-simulator || echo ios)"
SYSROOT="${BUILD_DIR}/sysroot"
PHP_BUILD_DIR="${BUILD_DIR}/php-build"
PHP_VERSION="${MYPHP_PHONE_PHP_VERSION:-8.5.12}"
PHP_SRC_DIR="${PHONE_BUILD}/android/php-${PHP_VERSION}"

SDK_PATH="$(xcrun --sdk "$IOS_SDK" --show-sdk-path)"
IOS_TARGET="arm64-apple-ios16.0$([ "$IOS_SDK" = iphonesimulator ] && echo -simulator || true)"
OPENSSL_TARGET="$([ "$IOS_SDK" = iphonesimulator ] && echo iossimulator-arm64-xcrun || echo ios64-xcrun)"
OPENSSL_VERSION="3.4.1"
CURL_VERSION="8.12.1"
LIBXML2_VERSION="2.13.6"

echo "==> Using iOS SDK: ${SDK_PATH}"
echo "==> Target Architecture: ${IOS_TARGET}"

mkdir -p "${BUILD_DIR}" "${SYSROOT}/lib" "${SYSROOT}/include"

# Whether libcurl.a hides its API: one built with curl's symbol hiding (before --disable-symbol-hiding below, a static
# libcurl's functions all hidden then) cannot be exported from the app, where Native\Curl finds it over FFI, and every
# request fails at run time ("Failed resolving C function 'curl_easy_init'"). Such a library is built again.
curl_hidden() {
    [ -f "${SYSROOT}/lib/libcurl.a" ] && [[ "$(xcrun nm -m "${SYSROOT}/lib/libcurl.a" | grep ' _curl_easy_init$')" == *"private external"* ]]
}

# The launcher is compiled against the PHP source's own headers too (main.m includes main/php.h and sapi/embed/php_embed.h,
# which need main/streams, Zend/Optimizer and ext/standard): shared with the Android build, in build/android/php-<version>.
# An archive made before they were packed lacks some; they are fetched from the PHP source, as Android's script does.
ensure_php_headers() {
    [ -d "${PHP_SRC_DIR}/main" ] || return 0
    if [ ! -f "${PHP_SRC_DIR}/main/streams/php_stream_context.h" ] || [ ! -f "${PHP_SRC_DIR}/Zend/Optimizer/zend_optimizer.h" ] \
        || [ ! -f "${PHP_SRC_DIR}/sapi/embed/php_embed.h" ] || [ ! -f "${PHP_SRC_DIR}/ext/standard/php_standard.h" ]; then
        echo "==> Fetching missing PHP ${PHP_VERSION} headers..."
        curl -fsSL "https://www.php.net/distributions/php-${PHP_VERSION}.tar.gz" \
            | tar -xz -C "${PHONE_BUILD}/android" \
                "php-${PHP_VERSION}/main/streams" \
                "php-${PHP_VERSION}/Zend/Optimizer" \
                "php-${PHP_VERSION}/sapi/embed" \
                "php-${PHP_VERSION}/ext/standard"
    fi
}
ensure_php_headers

# Fast-path: download prebuilt iOS runtime archive when libphp.a is not yet built locally
RUNTIME_NAME="$([ "$IOS_SDK" = iphonesimulator ] && echo ios-simulator-arm64 || echo ios-arm64)"
PREBUILT_URL="${MYPHP_PREBUILT_URL:-https://github.com/owner888/myphp/releases/download/runtime-php-${PHP_VERSION}}/myphp-runtime-${RUNTIME_NAME}-php-${PHP_VERSION}.tar.gz"
# Made again when this script changed since (an extension added, as curl was), by the prebuilt archive as a first run gets it:
# in a checkout, whose script a developer edited, from source, as the archive does not have the edit yet.
FROM_SOURCE="${MYPHP_BUILD_FROM_SOURCE:-0}"
if runtime_is_stale "${BUILD_DIR}/libs/libphp.a" "$BUILD_SCRIPT" ||
    { [ -f "${BUILD_DIR}/libs/libphp.a" ] && ! ios_php_has_resolver "$BUILD_DIR"; }; then
    echo "==> iOS runtime is stale or lacks dual-stack PHP streams: making it again"
    rm -f "${BUILD_DIR}/libs/libphp.a" "${PHP_BUILD_DIR}/Makefile"
    [ -d "${ROOT_DIR}/.git" ] && FROM_SOURCE=1
fi
if [ ! -f "${BUILD_DIR}/libs/libphp.a" ] && [ "$FROM_SOURCE" != "1" ]; then
    echo "==> Trying prebuilt iOS PHP runtime (${RUNTIME_NAME})..."
    TMP_TAR="${BUILD_DIR}/runtime-prebuilt.tar.gz"
    if curl -fsSL --connect-timeout 10 --max-time 180 -o "${TMP_TAR}" "${PREBUILT_URL}" 2>/dev/null; then
        echo "==> Extracting prebuilt iOS runtime..."
        tar -xzf "${TMP_TAR}" --strip-components=1 -C "${PHONE_BUILD}" && rm -f "${TMP_TAR}" # its members are build/ios*/... and build/android/...
        if ios_php_has_resolver "$BUILD_DIR" && [ -f "${SYSROOT}/lib/libcurl.a" ] && ! curl_hidden; then
            ensure_php_headers
            touch "${BUILD_DIR}/libs/libphp.a"
            runtime_stamp "${BUILD_DIR}/libs/libphp.a" "$BUILD_SCRIPT"
            echo "==> Prebuilt iOS PHP embed runtime ready:"
            ls -lh "${BUILD_DIR}/libs/libphp.a"
            exit 0
        fi
        echo "==> Incompatible prebuilt iOS runtime: need dual-stack PHP streams and visible curl"
        rm -f "${BUILD_DIR}/libs/libphp.a" "${PHP_BUILD_DIR}/Makefile"
    fi
    rm -f "${TMP_TAR}"
    echo "==> Prebuilt runtime not available; building from source..."
fi

export PATH="/opt/homebrew/opt/bison/bin:/opt/homebrew/bin:${PATH}"
export CC="$(xcrun --sdk "$IOS_SDK" -f clang)"
export CXX="$(xcrun --sdk "$IOS_SDK" -f clang++)"
export AR="ar"
export RANLIB="ranlib"

# 1. Build libffi for iOS
if [ ! -f "${SYSROOT}/lib/libffi.a" ]; then
    echo "==> Preparing libffi for iOS..."
    if [ ! -d "${PHONE_BUILD}/android/libffi-src" ]; then
        mkdir -p "${PHONE_BUILD}/android"
        git clone --depth 1 --branch v3.4.6 https://github.com/libffi/libffi.git "${PHONE_BUILD}/android/libffi-src"
    fi
    if [ ! -f "${PHONE_BUILD}/android/libffi-src/configure" ]; then
        (cd "${PHONE_BUILD}/android/libffi-src" && ./autogen.sh)
    fi
    mkdir -p "${BUILD_DIR}/libffi-build"
    cd "${BUILD_DIR}/libffi-build"
    "${PHONE_BUILD}/android/libffi-src/configure" \
        --host=arm64-apple-darwin \
        --prefix="${SYSROOT}" \
        --enable-static \
        --disable-shared \
        --disable-docs \
        CC="${CC}" \
        CFLAGS="-target ${IOS_TARGET} -isysroot ${SDK_PATH} -O2 -fPIC"
    /usr/bin/sed -i '' 's/#define HAVE_AS_CFI_PSEUDO_OP 1/\/* #undef HAVE_AS_CFI_PSEUDO_OP *\//' fficonfig.h || true
    make -j8
    make install
fi

# 2. OpenSSL and curl, static, into the app's binary (package-ios-app.sh links them): PHP's curl and openssl
# extensions, and Native\Curl over FFI, which finds libcurl's symbols in the process. No CA bundle is built
# in: main.m sets SSL_CERT_FILE to the app's cacert.pem, which OpenSSL's default paths honor (--with-ca-fallback).
if [ ! -f "${SYSROOT}/lib/libssl.a" ]; then
    echo "==> Preparing OpenSSL ${OPENSSL_VERSION} for iOS..."
    cd "${BUILD_DIR}"
    if [ ! -f "openssl-${OPENSSL_VERSION}.tar.gz" ]; then
        curl -L -o "openssl-${OPENSSL_VERSION}.tar.gz" "https://github.com/openssl/openssl/releases/download/openssl-${OPENSSL_VERSION}/openssl-${OPENSSL_VERSION}.tar.gz"
    fi
    rm -rf "openssl-${OPENSSL_VERSION}"
    tar -xzf "openssl-${OPENSSL_VERSION}.tar.gz"
    cd "openssl-${OPENSSL_VERSION}"
    ./Configure "$OPENSSL_TARGET" --prefix="${SYSROOT}" --libdir=lib no-shared no-tests no-apps no-docs no-async \
        CC="${CC}" CFLAGS="-target ${IOS_TARGET} -isysroot ${SDK_PATH} -O2 -fPIC"
    make -j8 build_libs
    make install_dev
fi

if curl_hidden; then
    echo "==> libcurl.a hides its API (built with symbol hiding): building curl again"
    rm -f "${SYSROOT}/lib/libcurl.a" "${SYSROOT}/lib/libcurl.la"
fi
if [ ! -f "${SYSROOT}/lib/libcurl.a" ]; then
    echo "==> Preparing curl ${CURL_VERSION} for iOS..."
    cd "${BUILD_DIR}"
    if [ ! -f "curl-${CURL_VERSION}.tar.gz" ]; then
        curl -L -o "curl-${CURL_VERSION}.tar.gz" "https://curl.se/download/curl-${CURL_VERSION}.tar.gz"
    fi
    rm -rf "curl-${CURL_VERSION}"
    tar -xzf "curl-${CURL_VERSION}.tar.gz"
    cd "curl-${CURL_VERSION}"
    ./configure \
        --host=arm64-apple-darwin \
        --prefix="${SYSROOT}" \
        --enable-static --disable-shared \
        --with-openssl="${SYSROOT}" --with-zlib \
        --with-ca-fallback --without-ca-bundle --without-ca-path \
        --disable-ldap --disable-ldaps --disable-rtsp --disable-dict --disable-telnet --disable-tftp --disable-pop3 --disable-imap --disable-smtp --disable-gopher --disable-mqtt --disable-smb \
        --without-libpsl --without-libidn2 --without-brotli --without-zstd --without-nghttp2 --without-librtmp \
        --disable-symbol-hiding \
        --disable-manual --disable-docs \
        CC="${CC}" CFLAGS="-target ${IOS_TARGET} -isysroot ${SDK_PATH} -O2 -fPIC -I${SYSROOT}/include" \
        CPPFLAGS="-target ${IOS_TARGET} -isysroot ${SDK_PATH} -I${SYSROOT}/include" \
        LDFLAGS="-target ${IOS_TARGET} -isysroot ${SDK_PATH} -L${SYSROOT}/lib" \
        PKG_CONFIG_PATH="${SYSROOT}/lib/pkgconfig"
    make -j8
    make install
fi

# 3. Configure & Build PHP embed static library
# libxml2, static: PHP's xml, xmlreader, xmlwriter, dom and simplexml (UI\Svg reads SVG with XMLReader)
if [ ! -f "${SYSROOT}/lib/libxml2.a" ]; then
    echo "==> Preparing libxml2 ${LIBXML2_VERSION} for iOS..."
    cd "${BUILD_DIR}"
    if [ ! -f "libxml2-${LIBXML2_VERSION}.tar.xz" ]; then
        curl -L -o "libxml2-${LIBXML2_VERSION}.tar.xz" "https://download.gnome.org/sources/libxml2/${LIBXML2_VERSION%.*}/libxml2-${LIBXML2_VERSION}.tar.xz"
    fi
    rm -rf "libxml2-${LIBXML2_VERSION}"
    tar -xf "libxml2-${LIBXML2_VERSION}.tar.xz"
    cd "libxml2-${LIBXML2_VERSION}"
    ./configure \
        --host=arm64-apple-darwin \
        --prefix="${SYSROOT}" \
        --enable-static --disable-shared \
        --without-python --without-lzma --without-zlib --without-iconv --without-icu --without-http --without-debug \
        CC="${CC}" CFLAGS="-target ${IOS_TARGET} -isysroot ${SDK_PATH} -O2 -fPIC" \
        CPPFLAGS="-target ${IOS_TARGET} -isysroot ${SDK_PATH}"
    make -j8
    make install
fi

# A validated prebuilt runtime has the launcher headers but no configure
# script. Do not fetch the full PHP source just to reuse that runtime.
if [ ! -f "${PHP_SRC_DIR}/configure" ] && { [ ! -f "${BUILD_DIR}/libs/libphp.a" ] || [ ! -f "${PHP_SRC_DIR}/main/php.h" ]; }; then
    mkdir -p "${PHONE_BUILD}/android"
    cd "${PHONE_BUILD}/android"
    if [ ! -f "php-${PHP_VERSION}.tar.gz" ]; then
        curl -L -o "php-${PHP_VERSION}.tar.gz" "https://www.php.net/distributions/php-${PHP_VERSION}.tar.gz"
    fi
    tar -xzf "php-${PHP_VERSION}.tar.gz"
fi
# PHP 8.3's configure only enables MAP_ANON shared memory when cross-compiling for *linux*, so --enable-opcache fails on
# freshly extracted sources when targeting arm64-apple-darwin / arm64-apple-ios unless *darwin* is added to that case.
if grep -q '\*linux\*)' "${PHP_SRC_DIR}/configure" 2>/dev/null; then
    /usr/bin/sed -i '' 's/\*linux\*)/\*linux\* | \*darwin\* | \*apple\*)/' "${PHP_SRC_DIR}/configure"
fi

if [ ! -f "${BUILD_DIR}/libs/libphp.a" ]; then
    echo "==> Configuring PHP for iOS..."
    mkdir -p "${PHP_BUILD_DIR}"
    cd "${PHP_BUILD_DIR}"

    export CFLAGS="-target ${IOS_TARGET} -isysroot ${SDK_PATH} -O2 -fPIC -DDARWIN -DBIND_8_COMPAT -I${SYSROOT}/include"
    export CXXFLAGS="-target ${IOS_TARGET} -isysroot ${SDK_PATH} -O2 -fPIC -DDARWIN -DBIND_8_COMPAT -I${SYSROOT}/include"
    export LDFLAGS="-target ${IOS_TARGET} -isysroot ${SDK_PATH} -L${SYSROOT}/lib"
    export CPPFLAGS="-target ${IOS_TARGET} -isysroot ${SDK_PATH} -I${SYSROOT}/include"
    # pkg-config reads the sysroot's .pc files and nothing of the host's: a runtime unpacked from an archive has none, and a
    # Homebrew's libcurl.pc is the Mac's (-lcurl -lldap), whose -lldap the iPhone SDK has not ("library 'ldap' not found").
    export PKG_CONFIG_LIBDIR="${SYSROOT}/lib/pkgconfig"
    unset PKG_CONFIG_PATH
    export PKG_CONFIG="pkg-config --static" # libcurl.a's and OpenSSL's own dependencies into libphp.a's link line
    # The libraries configure asks pkg-config for are named outright, so that no .pc is needed for any
    export OPENSSL_CFLAGS="-I${SYSROOT}/include" OPENSSL_LIBS="-L${SYSROOT}/lib -lssl -lcrypto"
    export LIBXML_CFLAGS="-I${SYSROOT}/include/libxml2" LIBXML_LIBS="-L${SYSROOT}/lib -lxml2 -lm"
    export CURL_CFLAGS="-I${SYSROOT}/include" CURL_LIBS="-L${SYSROOT}/lib -lcurl -lssl -lcrypto -lz"
    export FFI_CFLAGS="-I${SYSROOT}/include" FFI_LIBS="-L${SYSROOT}/lib -lffi"
    export ZLIB_CFLAGS="-I${SYSROOT}/include" ZLIB_LIBS="-lz" # the SDK's zlib, no .pc of its own; configure takes an empty ZLIB_CFLAGS for unset

    # PHP 8.5 cannot run the getaddrinfo probe when cross-compiling and
    # defaults to no for Darwin, even with IPv6 enabled. Both iOS SDKs
    # provide it. Reconfigure an interrupted build with the old answer too.
    if [ ! -f Makefile ] || ! grep -qx '#define HAVE_GETADDRINFO 1' main/php_config.h 2>/dev/null; then
        "${PHP_SRC_DIR}/configure" \
            --host=arm64-apple-darwin \
            --target=arm64-apple-ios \
            --prefix="${SYSROOT}" \
            --enable-embed=static \
            --disable-all \
            --disable-cgi \
            --disable-cli \
            --disable-phpdbg \
            --without-pear \
            --with-ffi \
            --enable-opcache \
            --disable-opcache-jit \
            --enable-mbstring \
            --disable-mbregex \
            --enable-ctype \
            --enable-filter \
            --enable-tokenizer \
            --with-zlib \
            --with-curl \
            --with-openssl \
            --with-libxml \
            --enable-dom \
            --enable-simplexml \
            --enable-xml \
            --enable-xmlreader \
            --enable-xmlwriter \
            --without-pcre-jit \
            ac_cv_type_long_double=yes \
            ac_cv_type_uid_t=yes \
            ac_cv_type_gid_t=yes \
            ac_cv_func_strlcpy=yes \
            ac_cv_func_strlcat=yes \
            ac_cv_func_fnmatch=yes \
            ac_cv_func_getpgrp=yes \
            ac_cv_func_setpgrp=yes \
            ac_cv_func_getpgrp_void=yes \
            ac_cv_func_setpgrp_void=yes \
            ac_cv_func_posix_spawn_file_actions_addchdir=no \
            ac_cv_func_posix_spawn_file_actions_addchdir_np=no \
            php_cv_func_getaddrinfo=yes \
            php_cv_shm_mmap_anon=yes \
            php_cv_shm_mmap_posix=no \
            php_cv_shm_ipc=no \
            ac_cv_shm_mmap_anon=yes \
            ac_cv_shm_mmap_posix=no \
            ac_cv_shm_ipc=no

        # Patch Darwin/Apple headers
        /usr/bin/sed -i '' 's/#define uid_t int/\/* #undef uid_t *\//' main/php_config.h || true
        /usr/bin/sed -i '' 's/#define gid_t int/\/* #undef gid_t *\//' main/php_config.h || true
        /usr/bin/sed -i '' 's/#define HAVE_POSIX_SPAWN_FILE_ACTIONS_ADDCHDIR 1/\/* #undef HAVE_POSIX_SPAWN_FILE_ACTIONS_ADDCHDIR *\//' main/php_config.h || true
        /usr/bin/sed -i '' 's/#define HAVE_POSIX_SPAWN_FILE_ACTIONS_ADDCHDIR_NP 1/\/* #undef HAVE_POSIX_SPAWN_FILE_ACTIONS_ADDCHDIR_NP *\//' main/php_config.h || true
        echo "#define HAVE_LONG_DOUBLE 1" >> main/php_config.h
    fi

    echo "==> Compiling PHP static library..."
    make -j8
    mkdir -p "${BUILD_DIR}/libs"
    cp libs/libphp.a "${BUILD_DIR}/libs/libphp.a"
    if ! ios_php_has_resolver "$BUILD_DIR"; then
        echo "error: iOS PHP streams were built without IPv6/getaddrinfo" >&2
        exit 1
    fi
fi
runtime_stamp "${BUILD_DIR}/libs/libphp.a" "$BUILD_SCRIPT"

echo "==> Built iOS PHP embed runtime:"
ls -lh "${BUILD_DIR}/libs/libphp.a"
