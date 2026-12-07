#!/bin/bash
# usage: probe.sh <base> <suffix>
B=$1; S=$2
K="private/copies/0000spike-$S/photo.jpg"; C="spike-$S/public-control.jpg"
b64() { printf '%s' "$1" | base64 | tr '+/' '-_' | tr -d '='; }
probe() { r=$(curl -s -o /tmp/probe.out -D /tmp/probe.h -w "%{http_code}" "$B$1"); cs=$(grep -i "^x-cache-status" /tmp/probe.h | tr -d '\r' | cut -d' ' -f2); sz=$(wc -c < /tmp/probe.out | tr -d ' '); echo "$r ${cs:--} ${sz}B  $1"; }
echo "-- controls (non-private key)"
probe "/original/$C"
probe "/preset:puzzle_small/plain/$C"
echo "-- private key"
probe "/original/$K"
probe "/preset:puzzle_small/plain/$K"
probe "/plain/$K"
probe "/rs:fit:50:50/preset:avatar/plain/$K"
probe "/raw:1/plain/$K"
probe "/preset:puzzle_small/plain/priv%61te/copies/0000spike-$S/photo.jpg"
probe "/preset:puzzle_small/plain/priv%2561te/copies/0000spike-$S/photo.jpg"
probe "/original//$K"
probe "/original/./$K"
probe "/original/x/../$K"
probe "/preset:puzzle_small/$(b64 "$K")"
probe "/preset:puzzle_small/$(b64 "$K").jpg"
probe "/raw:1/$(b64 "$K")"
probe "/preset:puzzle_small/plain/s3://puzzle/$K"
