# Sourced by the phone packaging scripts, after ROOT_DIR: the SQLite that Plugins\Sqlite (and MyPHP\Data over it) uses
# on a phone, the same release and features as the desktop libraries of src/Plugins/Sqlite/myphp-plugin.json, so that
# an app finds the same SQLite on every platform. Android links it as libmyphp-sqlite3.so; iOS into the app, as libcurl.

# The features the plugin documents (Sqlite.php): foreign keys on, FTS5 and R*Tree in (JSON is built in), no extensions.
SQLITE_DEFINES=(-DSQLITE_THREADSAFE=1 -DSQLITE_DEFAULT_FOREIGN_KEYS=1 -DSQLITE_ENABLE_FTS5 -DSQLITE_ENABLE_RTREE -DSQLITE_OMIT_LOAD_EXTENSION)

# Whether the app in $1 uses SQLite: it names the plugin or the model layer.
app_uses_sqlite() {
    [ -n "$1" ] && grep -rEq --include='*.php' --exclude-dir=vendor --exclude-dir=build --exclude-dir=dist 'Plugins\\Sqlite|MyPHP\\Data\\' "$1" 2>/dev/null
}

# Prints the path of sqlite3.c of the plugin's release, downloaded into $1 once.
sqlite_amalgamation() {
    local dir="$1" url name
    url="$(php -r '$m = json_decode(file_get_contents($argv[1]), true, 32, JSON_THROW_ON_ERROR); echo $m["libraries"][0]["source"];' "${ROOT_DIR}/src/Plugins/Sqlite/myphp-plugin.json")"
    name="$(basename "$url" .zip)"
    if [ ! -f "${dir}/${name}/sqlite3.c" ]; then
        mkdir -p "$dir"
        curl -fsSL -o "${dir}/${name}.zip" "$url"
        unzip -qo "${dir}/${name}.zip" -d "$dir"
        rm -f "${dir}/${name}.zip"
    fi
    printf '%s/%s/sqlite3.c\n' "$dir" "$name"
}
