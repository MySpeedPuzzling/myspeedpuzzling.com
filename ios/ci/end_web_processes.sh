#!/usr/bin/env bash
# Ends a simulator's web content processes when EndedTabsWalkTests asks - what iOS does to hidden tabs when it needs the
# memory. Only that simulator's: the children of its own launchd_sim, each by its PID.
#
#     ios/ci/end_web_processes.sh <simulator udid> <dir>     # the same <dir> as TEST_RUNNER_MSP_END_PROCESSES
set -u

UDID=$1
DIR=$2
mkdir -p "$DIR"
rm -f "$DIR/ask" "$DIR/done"

while true; do
    if [ -f "$DIR/ask" ]; then
        rm -f "$DIR/ask"
        LAUNCHD=$(ps -axo pid=,command= | awk -v udid="$UDID" '/launchd_sim/ && index($0, udid) && !/awk/ { print $1 }' | head -1)
        PIDS=$(ps -axo pid=,ppid=,command= | awk -v parent="$LAUNCHD" 'parent != "" && $2 == parent && /com\.apple\.WebKit\.WebContent/ { print $1 }')
        COUNT=0
        for PID in $PIDS; do
            kill -9 "$PID" 2>/dev/null && COUNT=$((COUNT + 1))
        done
        echo "$COUNT" > "$DIR/done.new" && mv "$DIR/done.new" "$DIR/done"
    fi
    sleep 0.5
done
