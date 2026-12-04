"""Revoke the "Apple Development" certificate(s) this CI run created (ios.yml, step after the upload).

xcodebuild -allowProvisioningUpdates creates a new development certificate on every fresh runner, and the team may
hold only a few. This revokes exactly the certificates found in the runner's keychain, matched by their full DER
content against App Store Connect - never by name or date, so a parallel run's certificate and the cloud-managed
distribution certificate stay. Never fails the build: every problem is printed as a warning and the script exits 0.

Usage: revoke_run_dev_certificates.py <AuthKey.p8> <certificates.pem>   (env APP_STORE_CONNECT_KEY_ID / _ISSUER_ID)
"""

import base64
import json
import os
import re
import sys
import time
import urllib.request

import jwt

API = "https://api.appstoreconnect.apple.com/v1/certificates"
DEVELOPMENT_TYPES = {"DEVELOPMENT", "IOS_DEVELOPMENT"}


def warn(message):
    print(f"::warning::{message}")


def token(key_path):
    with open(key_path) as handle:
        key = handle.read()
    now = int(time.time())
    return jwt.encode(
        {"iss": os.environ["APP_STORE_CONNECT_ISSUER_ID"], "iat": now, "exp": now + 600, "aud": "appstoreconnect-v1"},
        key,
        algorithm="ES256",
        headers={"kid": os.environ["APP_STORE_CONNECT_KEY_ID"]},
    )


def call(method, url, bearer):
    request = urllib.request.Request(url, method=method, headers={"Authorization": f"Bearer {bearer}"})
    with urllib.request.urlopen(request, timeout=30) as response:
        body = response.read()
    return json.loads(body) if body else None


def local_certificates(pem_path):
    with open(pem_path) as handle:
        pem = handle.read()
    blocks = re.findall(r"-----BEGIN CERTIFICATE-----(.*?)-----END CERTIFICATE-----", pem, re.S)
    return {"".join(block.split()) for block in blocks}


def main():
    key_path, pem_path = sys.argv[1], sys.argv[2]
    mine = local_certificates(pem_path)
    if not mine:
        print("no development certificate in the keychain")
        return
    bearer = token(key_path)
    url = f"{API}?limit=200&fields[certificates]=certificateType,certificateContent,expirationDate"
    remote = call("GET", url, bearer)["data"]
    revoked = 0
    for certificate in remote:
        attributes = certificate["attributes"]
        if attributes.get("certificateType") not in DEVELOPMENT_TYPES:
            continue
        content = "".join((attributes.get("certificateContent") or "").split())
        if content and content in mine:
            call("DELETE", f"{API}/{certificate['id']}", bearer)
            revoked += 1
            print(f"revoked this run's development certificate {certificate['id']}")
    left = sum(1 for c in remote if c["attributes"].get("certificateType") in DEVELOPMENT_TYPES) - revoked
    print(f"revoked {revoked}, development certificates left on the team: {left}")
    if revoked == 0:
        warn("this run's development certificate was not found in App Store Connect - check the team's certificates")


if __name__ == "__main__":
    try:
        main()
    except Exception as error:  # never fail the build over the clean-up; the message never holds the key
        warn(f"could not revoke this run's development certificate: {type(error).__name__}: {error}")
