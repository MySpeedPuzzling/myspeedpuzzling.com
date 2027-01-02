#!/usr/bin/env bash
# The iPad walk in one go (docs/features/mobile-apps/ipad.md "To walk"): the pages of IPadWalkTests on a mini and on a 13",
# signed in, upright and on the side, with pictures. Only from a git worktree; everything it makes is its own.
#
#     ios/ci/ipad_walk.sh prepare             # test data of its own, the web server, the build (no simulator)
#     ios/ci/ipad_walk.sh walk [mini|13]      # boots ONE iPad at a time: light + dark in English, light in German
#     ios/ci/ipad_walk.sh open [mini|13]      # the same iPad to walk by hand: the app installed, the Simulator in front
#     ios/ci/ipad_walk.sh clean               # its iPads, server, data and build
#
#     RUNTIME=26 ios/ci/ipad_walk.sh walk mini      another iPadOS (default: the newest one installed)
#     IPAD=<udid> ... walk 13                      an iPad that is there already (`clean` leaves it)
#     SETS="light:en" ONLY=test04ShareAndTurn ...   one look and language, one test
#
# Pictures: $OUT (default ios/build/walk/pictures), a folder for each iPad, look and language.
set -euo pipefail

cd "$(dirname "$0")/../.."
ROOT=$PWD
SLUG=$(basename "$ROOT" | tr -- '-' '_')
[ -f "$ROOT/.git" ] || { echo "only in a git worktree: it makes a database and a server of its own" >&2; exit 1; }
WORK=$ROOT/ios/build/walk
OUT=${OUT:-$WORK/pictures}
DATA=${DATA:-sp_${SLUG}_test_walk}
EMAIL=player4@speedpuzzling.cz
PASSWORD="ipad-walk-1" # of the fixtures' player, in this copy only
PSQL=(docker exec -i speedpuzzlingcz-postgres-1 psql -v ON_ERROR_STOP=1 -q -U postgres)

model() { case $1 in mini) echo "iPad mini" ;; 13) echo "iPad Pro 13" ;; *) echo "mini or 13, not $1" >&2; exit 1 ;; esac; }

# One of our own, by its name (`bin/worktree cleanup` knows it too), or the one named in $IPAD
udid() {
    [ -z "${IPAD:-}" ] || { echo "$IPAD"; return; }
    MODEL=$(model "$1") NAME=wt_$SLUG-ipad-$1-${RUNTIME:-newest} RUNTIME=${RUNTIME:-} python3 - <<'P'
import json, os, subprocess, sys
def simctl(*a): return subprocess.run(["xcrun", "simctl", *a], check=True, capture_output=True, text=True).stdout
name, model, wanted = os.environ["NAME"], os.environ["MODEL"], os.environ["RUNTIME"]
for devices in json.loads(simctl("list", "devices", "available", "-j"))["devices"].values():
    for d in devices:
        if d["name"] == name: print(d["udid"]); sys.exit()
runtimes = [r for r in json.loads(simctl("list", "runtimes", "available", "-j"))["runtimes"] if r["platform"] == "iOS"
            and (not wanted or r["version"].split(".")[0] == wanted.split(".")[0])
            and any(t["name"].startswith(model) for t in r["supportedDeviceTypes"])] # one made for a single iPhone has the same version
if not runtimes: sys.exit(f"no iPadOS {wanted} with an {model} installed")
runtime = max(runtimes, key=lambda r: [int(n) for n in r["version"].split(".")])
kind = next((t for t in reversed(runtime["supportedDeviceTypes"]) if t["name"].startswith(model)))
print(simctl("create", name, kind["identifier"], runtime["identifier"]).strip())
P
}

site() { cat "$WORK/site" 2>/dev/null || { echo "first: $0 prepare" >&2; exit 1; }; }

language() { printf "update player set locale = :'l' where id = '018d0000-0000-0000-0000-000000000005';\n" | "${PSQL[@]}" -d "$DATA" -v l="$1"; }

# An old build looks like a working site: old pages, and no card or menu without a word about why. So before every walk: the scripts
# know the app's newest part, and a page made for the app has it
check_site() {
    local site=$1 jar page token plist agent='Hotwire Native iOS; Turbo Native iOS; bridge-components: [live-card top-bar side-menu]'
    # Read to the end: `grep -q` stops at the first hit, and pipefail takes curl's broken pipe for a missing script
    curl -sf -m 60 "$site/build/app.js" | grep native_live_card > /dev/null || { echo "$site serves scripts without native_live_card: an old public/build (docs/worktrees.md)" >&2; return 1; }
    jar=$(mktemp)
    token=$(curl -s -m 60 -A "$agent" -c "$jar" -b "$jar" "$site/login" | grep -oE 'name="_csrf_token"[^>]*value="[^"]*"' | head -1 | sed 's/.*value="//;s/"$//')
    curl -s -m 60 -o /dev/null -A "$agent" -c "$jar" -b "$jar" -H "Origin: $site" -H "Referer: $site/login" \
        --data-urlencode "email=$EMAIL" --data-urlencode "password=$PASSWORD" --data-urlencode "_csrf_token=$token" "$site/login"
    page=$(curl -sL -m 60 -A "$agent" -c "$jar" -b "$jar" "$site/en/stopwatch")
    rm -f "$jar"
    grep -q 'data-controller="native-live-card"' <<< "$page" || { echo "$site: the stopwatch page has no part for the card (signed in as $EMAIL?)" >&2; return 1; }
    # The app and its widgets as well: a walk never touches the real site
    for plist in ios/build/walk/dd/Build/Products/Debug-iphonesimulator/MySpeedPuzzling.app/{Info.plist,PlugIns/*.appex/Info.plist}; do
        [ ! -f "$plist" ] || [ "$(plutil -extract MSPBaseURL raw "$plist")" = "$site" ] || { echo "$plist is built for another site" >&2; return 1; }
    done
    echo "the site is right: $site"
}

boot() {
    xcrun simctl boot "$1" 2>/dev/null || true
    xcrun simctl bootstatus "$1" -b >/dev/null
}

prepare() {
    mkdir -p "$WORK"
    # Any test run brings the test database up to date with this branch (tests/bootstrap.php); the walk gets a copy
    bin/worktree phpunit tests/DatabaseClockCoverageTest.php | tail -2
    echo "select 1 from pg_database where datname = '$DATA'" | "${PSQL[@]}" -At | grep -q 1 \
        || echo "create database $DATA template sp_${SLUG}_test" | "${PSQL[@]}"
    # Scripts and styles of this branch: without its own entrypoints.json bin/worktree lends the main checkout's, read-only
    [ -s public/build/app.js ] || { mkdir -p public/build && echo '{"entrypoints":{}}' > public/build/entrypoints.json; }
    bin/worktree run npm run dev > "$WORK/assets.log" 2>&1 || { tail -20 "$WORK/assets.log" >&2; exit 1; }
    local hash
    hash=$(bin/worktree console security:hash-password --no-ansi --no-interaction "$PASSWORD" 2>/dev/null | grep -oE '\$(2y|argon2id)\$[^ ]+' | head -1)
    [ -n "$hash" ] || { echo "no password hash" >&2; exit 1; }
    printf "update user_account set password = :'h' where email = :'e';\n" | "${PSQL[@]}" -d "$DATA" -v h="$hash" -v e="$EMAIL"
    local port
    port=$(bin/worktree serve --database "$DATA" -e MAILER_DSN=null://null -e STRIPE_API_KEY=sk_test_dummy | grep -oE 'http://127\.0\.0\.1:[0-9]+' | head -1 | sed 's/.*://')
    [ -n "$port" ] || { echo "the web server did not start" >&2; exit 1; }
    echo "http://127.0.0.1:$port" > "$WORK/site"
    check_site "$(site)"
    (cd ios && xcodegen generate >/dev/null && nice xcodebuild -project MySpeedPuzzling.xcodeproj -scheme MySpeedPuzzling \
        -destination 'generic/platform=iOS Simulator' ARCHS=arm64 -derivedDataPath build/walk/dd -quiet \
        "MSP_BASE_URL=http://127.0.0.1:$port" 'SWIFT_ACTIVE_COMPILATION_CONDITIONS=$(inherited) MSP_STORE_SHOTS' build-for-testing)
    echo "ready: $(site)"
}

walk() {
    local which site ipad set look lang folder failed=0
    site=$(site)
    check_site "$site"
    for which in ${1:-mini 13}; do
        ipad=$(udid "$which")
        boot "$ipad"
        for set in ${SETS:-light:en dark:en light:de}; do
            look=${set%:*} lang=${set#*:}
            folder=$OUT/$which-${RUNTIME:-newest}-$look-$lang
            mkdir -p "$folder"
            language "$lang"
            echo "== $which, $look, $lang -> $folder"
            (cd ios && TEST_RUNNER_MSP_IPAD_WALK=1 TEST_RUNNER_MSP_WALK_SITE=$site TEST_RUNNER_MSP_WALK_LOOK=$look TEST_RUNNER_MSP_WALK_LANGUAGE=$lang \
                TEST_RUNNER_MSP_WALK_EMAIL=$EMAIL TEST_RUNNER_MSP_WALK_PASSWORD=$PASSWORD TEST_RUNNER_MSP_WALK_SCREENSHOTS=$folder \
                xcodebuild -project MySpeedPuzzling.xcodeproj -scheme MySpeedPuzzling -destination "id=$ipad" -derivedDataPath build/walk/dd \
                -only-testing:"MySpeedPuzzlingUITests/IPadWalkTests${ONLY:+/$ONLY}" test-without-building 2>&1 \
                | tee "$folder/log.txt" | grep -E "error:|Test Case .*(passed|failed)|TEST EXECUTE") || failed=1
        done
        xcrun simctl shutdown "$ipad"
    done
    return $failed
}

by_hand() {
    local ipad
    site >/dev/null
    ipad=$(udid "${1:-mini}")
    boot "$ipad"
    xcrun simctl install "$ipad" ios/build/walk/dd/Build/Products/Debug-iphonesimulator/MySpeedPuzzling.app
    open -a Simulator --args -CurrentDeviceUDID "$ipad"
    xcrun simctl launch "$ipad" com.myspeedpuzzling.app -MSPProbeNoInternet YES
    echo "sign in: $EMAIL / $PASSWORD. Afterwards: xcrun simctl shutdown $ipad"
}

clean() {
    xcrun simctl list devices | grep -E "^ +wt_$SLUG-ipad-(mini|13)-" | grep -oE '[0-9A-F]{8}(-[0-9A-F]{4}){3}-[0-9A-F]{12}' | while read -r ipad; do
        xcrun simctl shutdown "$ipad" 2>/dev/null || true
        xcrun simctl delete "$ipad"
    done
    bin/worktree serve stop
    echo "drop database if exists $DATA" | "${PSQL[@]}"
    rm -rf "$WORK/dd" "$WORK/site"
    echo "kept: the pictures in $OUT"
}

case ${1:-} in
    prepare) prepare ;;
    walk) walk "${2:-}" ;;
    open) by_hand "${2:-}" ;;
    clean) clean ;;
    *) sed -n '2,17p' "$0"; exit 1 ;;
esac
