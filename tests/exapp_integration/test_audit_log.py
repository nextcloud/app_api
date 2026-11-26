# SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
"""ExApp entries in the admin audit log, written through AppAPI's audit_log endpoint."""

import json
import subprocess
import uuid
from base64 import b64encode

import pytest

from ._client import AppAPIClient
from .conftest import OCC

AUDIT_LOG = "/ocs/{version}.php/apps/app_api/api/v1/audit_log"


def _occ(*args: str, check: bool = True) -> str:
    """Output of occ, empty when it fails and `check` is off"""
    # Without --no-warnings, occ prints a notice before the output when PCNTL is missing
    r = subprocess.run(OCC + [*args, "--no-warnings"], capture_output=True, text=True)
    assert r.returncode == 0 or not check, f"occ {' '.join(args)}: {r.stdout}{r.stderr}"
    return r.stdout.strip() if r.returncode == 0 else ""


@pytest.fixture(scope="module")
def audit_log_file():
    """Path of the admin audit log, with admin_audit enabled for the tests of this module."""
    was_enabled = _occ("config:app:get", "admin_audit", "enabled", check=False) == "yes"
    loglevel = _occ("config:system:get", "loglevel", check=False)
    try:
        if not was_enabled:
            _occ("app:enable", "admin_audit")
        # admin_audit writes at info level, which the default log level drops
        _occ("config:system:set", "loglevel", "--type=integer", "--value=1")
        yield (_occ("config:system:get", "logfile_audit", check=False)
               or _occ("config:app:get", "admin_audit", "logfile", check=False)
               or _occ("config:system:get", "datadirectory") + "/audit.log")
    finally:
        if loglevel:
            _occ("config:system:set", "loglevel", "--type=integer", f"--value={loglevel}", check=False)
        else:
            _occ("config:system:delete", "loglevel", check=False)
        if not was_enabled:
            _occ("app:disable", "admin_audit", check=False)


def _audit_entries(path: str) -> list[dict]:
    # Read where occ runs, e.g. inside the Nextcloud container
    tail = subprocess.run(OCC[:OCC.index("php")] + ["tail", "-n", "100", path],
                          capture_output=True, text=True, check=True)
    return [json.loads(line) for line in tail.stdout.splitlines() if line.strip()]


def test_entry_is_written_with_placeholders_filled_by_name(
    client: AppAPIClient, app_id: str, audit_log_file: str,
) -> None:
    item = uuid.uuid4().hex
    r = client.request("POST", AUDIT_LOG.format(version="v2"), json={
        "operation": f"{app_id}.item.created",
        "message": "User {user} created item {item}",
        "parameters": {"item": item, "user": "alice"},
    })
    assert r.status_code == 200, r.text
    entry = next(e for e in _audit_entries(audit_log_file)
                 if e["data"].get("params", {}).get("item") == item)
    assert entry["message"] == f"ExApp {app_id}: User alice created item {item}"
    assert entry["user"] == "admin"
    assert entry["data"]["operation"] == f"{app_id}.item.created"
    assert entry["data"]["params"] == {"item": item, "user": "alice", "appId": app_id}


def test_wrong_secret_writes_nothing(client: AppAPIClient, app_id: str, audit_log_file: str) -> None:
    item = uuid.uuid4().hex
    r = client.request("POST", AUDIT_LOG.format(version="v2"), json={
        "operation": f"{app_id}.item.created", "message": "Created {item}", "parameters": {"item": item},
    }, headers={"AUTHORIZATION-APP-API": b64encode(b"admin:wrong_secret").decode()})
    assert r.status_code == 401, r.text
    assert item not in json.dumps(_audit_entries(audit_log_file))


@pytest.mark.parametrize(("operation", "message", "reason"), [
    ("app_api.ex_app.enabled", "Entry of another app", "Operation must be in the form {app_id}.entity.action"),
    ("{app_id}.item.created", "Created {missing}", "Message has the placeholder {{missing}} without a parameter"),
])
def test_invalid_entry_is_rejected(
    client: AppAPIClient, app_id: str, operation: str, message: str, reason: str,
) -> None:
    body = {"operation": operation.format(app_id=app_id), "message": message, "parameters": {}}
    r = client.request("POST", AUDIT_LOG.format(version="v2"), json=body)
    assert r.status_code == 400, r.text
    assert r.json()["ocs"]["meta"]["message"] == reason.format(app_id=app_id)
    r = client.request("POST", AUDIT_LOG.format(version="v1"), json=body)
    assert r.status_code == 200, r.text
    assert r.json()["ocs"]["meta"]["statuscode"] == 400
