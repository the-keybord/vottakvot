#!/usr/bin/env python3
"""
TikTak CLI — Zero-dependency Python 3 client for the TikTak Agent REST API.
Works across any project to create/manage resources, deploy micro-hosting folders,
and upload files directly to https://tik.tak.md (or any self-hosted/local TikTak URL).
"""

import argparse
import base64
import fnmatch
import io
import json
import mimetypes
import os
import sys
import urllib.error
import urllib.parse
import urllib.request
import uuid
import zipfile
from pathlib import Path

DEFAULT_URL = "https://tik.tak.md"
CONFIG_PATH = Path.home() / ".tiktak" / "config.json"
PROJECT_LINK_FILE = ".tiktak.json"

DEFAULT_EXCLUDE_DIRS = {
    ".git", ".hg", ".svn", "node_modules", ".venv", "venv", "env",
    "__pycache__", ".pytest_cache", ".mypy_cache", ".ruff_cache",
    ".idea", ".vscode", ".next", ".nuxt", ".agents", ".agent",
}

DEFAULT_EXCLUDE_FILES = {
    ".env", ".DS_Store", "Thumbs.db", ".tiktak.json", ".tiktakignore",
}

DEFAULT_EXCLUDE_GLOBS = [
    ".env.*", "*.pyc", "*.pyo", "*.swp", "*.swo",
]


def load_config() -> dict:
    if CONFIG_PATH.is_file():
        try:
            data = json.loads(CONFIG_PATH.read_text(encoding="utf-8"))
            if isinstance(data, dict):
                return data
        except Exception:
            pass
    return {}


def save_config(url: str, api_key: str) -> None:
    CONFIG_PATH.parent.mkdir(parents=True, exist_ok=True)
    payload = {
        "url": url.rstrip("/"),
        "api_key": api_key.strip(),
    }
    CONFIG_PATH.write_text(json.dumps(payload, indent=2) + "\n", encoding="utf-8")
    try:
        os.chmod(CONFIG_PATH, 0o600)
    except Exception:
        pass


def resolve_connection(args) -> tuple[str, str]:
    cfg = load_config()
    url = (
        getattr(args, "url", None)
        or os.environ.get("TIKTAK_URL")
        or cfg.get("url")
        or DEFAULT_URL
    ).rstrip("/")
    api_key = (
        getattr(args, "key", None)
        or os.environ.get("TIKTAK_API_KEY")
        or cfg.get("api_key")
        or ""
    ).strip()
    return url, api_key


def require_auth(args) -> tuple[str, str]:
    url, key = resolve_connection(args)
    if not key:
        msg = (
            "No TikTak API key configured. Generate a key in TikTak Dashboard -> "
            "'Agent API', then run:\n"
            f"  python \"{Path(__file__).resolve()}\" login --url {url} --key tk_live_..."
        )
        if getattr(args, "json", False):
            print(json.dumps({"success": False, "error": msg, "needs_login": True}))
        else:
            print(f"Error: {msg}", file=sys.stderr)
        sys.exit(2)
    return url, key


def build_multipart(fields: list[tuple[str, str]], files: list[tuple[str, str, bytes, str]]) -> tuple[bytes, str]:
    boundary = f"----TikTakBoundary{uuid.uuid4().hex}"
    buf = io.BytesIO()

    for name, value in fields:
        buf.write(f"--{boundary}\r\n".encode("utf-8"))
        buf.write(f'Content-Disposition: form-data; name="{name}"\r\n\r\n'.encode("utf-8"))
        buf.write(str(value).encode("utf-8"))
        buf.write(b"\r\n")

    for field_name, filename, data, content_type in files:
        safe_fn = filename.replace('"', "_")
        buf.write(f"--{boundary}\r\n".encode("utf-8"))
        buf.write(
            f'Content-Disposition: form-data; name="{field_name}"; filename="{safe_fn}"\r\n'.encode("utf-8")
        )
        buf.write(f"Content-Type: {content_type}\r\n\r\n".encode("utf-8"))
        buf.write(data)
        buf.write(b"\r\n")

    buf.write(f"--{boundary}--\r\n".encode("utf-8"))
    return buf.getvalue(), f"multipart/form-data; boundary={boundary}"


def api_request(
    base_url: str,
    api_key: str,
    action: str,
    method: str = "POST",
    query: dict | None = None,
    json_body: dict | None = None,
    multipart: tuple[list[tuple[str, str]], list[tuple[str, str, bytes, str]]] | None = None,
    timeout: int = 180,
) -> tuple[int, dict]:
    params = {"action": action}
    if query:
        for k, v in query.items():
            if v is not None and v != "":
                params[k] = v

    endpoint = f"{base_url}/api/agent.php?{urllib.parse.urlencode(params)}"
    headers = {
        "User-Agent": "TikTak-Agent-CLI/1.0",
        "Accept": "application/json",
    }
    if api_key:
        headers["Authorization"] = f"Bearer {api_key}"
        headers["X-API-Key"] = api_key

    data = None
    if multipart is not None:
        fields, files = multipart
        data, ct = build_multipart(fields, files)
        headers["Content-Type"] = ct
    elif json_body is not None:
        data = json.dumps(json_body).encode("utf-8")
        headers["Content-Type"] = "application/json; charset=utf-8"

    req = urllib.request.Request(endpoint, data=data, headers=headers, method=method)
    try:
        with urllib.request.urlopen(req, timeout=timeout) as resp:
            raw = resp.read().decode("utf-8", errors="replace")
            try:
                parsed = json.loads(raw)
            except Exception:
                parsed = {"success": False, "error": f"Non-JSON response: {raw[:300]}"}
            return resp.status, parsed
    except urllib.error.HTTPError as e:
        raw = e.read().decode("utf-8", errors="replace")
        try:
            parsed = json.loads(raw)
        except Exception:
            parsed = {"success": False, "error": f"HTTP {e.code}: {raw[:300]}"}
        return e.code, parsed
    except urllib.error.URLError as e:
        return 0, {"success": False, "error": f"Connection error to {base_url}: {e.reason}"}
    except Exception as e:
        return 0, {"success": False, "error": str(e)}


def emit(data: dict, as_json: bool, summary_lines: list[str] | None = None) -> None:
    if as_json:
        print(json.dumps(data, indent=2, ensure_ascii=False))
        return
    if not data.get("success"):
        print(f"Error: {data.get('error', 'Unknown error')}", file=sys.stderr)
        return
    if summary_lines:
        for line in summary_lines:
            print(line)
    else:
        print(json.dumps(data, indent=2, ensure_ascii=False))


def load_project_link() -> dict:
    p = Path.cwd() / PROJECT_LINK_FILE
    if p.is_file():
        try:
            d = json.loads(p.read_text(encoding="utf-8"))
            if isinstance(d, dict):
                return d
        except Exception:
            pass
    return {}


def save_project_link(code: str, res_type: str, deploy_dir: str = ".") -> None:
    p = Path.cwd() / PROJECT_LINK_FILE
    payload = {
        "code": code,
        "type": res_type,
        "dir": deploy_dir,
    }
    p.write_text(json.dumps(payload, indent=2) + "\n", encoding="utf-8")


def should_exclude(rel_posix: str, name: str, is_dir: bool, extra_globs: list[str]) -> bool:
    if is_dir and name in DEFAULT_EXCLUDE_DIRS:
        return True
    if not is_dir and name in DEFAULT_EXCLUDE_FILES:
        return True
    for pat in DEFAULT_EXCLUDE_GLOBS + extra_globs:
        if fnmatch.fnmatch(name, pat) or fnmatch.fnmatch(rel_posix, pat):
            return True
    return False


def zip_directory(target_dir: Path, extra_excludes: list[str]) -> tuple[bytes, int]:
    ignore_patterns = list(extra_excludes)
    ignore_file = target_dir / ".tiktakignore"
    if ignore_file.is_file():
        for line in ignore_file.read_text(encoding="utf-8", errors="ignore").splitlines():
            line = line.strip()
            if line and not line.startswith("#"):
                ignore_patterns.append(line.rstrip("/"))

    buf = io.BytesIO()
    file_count = 0
    with zipfile.ZipFile(buf, "w", compression=zipfile.ZIP_DEFLATED) as zf:
        for root, dirs, files in os.walk(target_dir):
            root_path = Path(root)
            rel_root = root_path.relative_to(target_dir)
            rel_root_posix = "" if str(rel_root) == "." else rel_root.as_posix()

            # Prune excluded directories in-place
            kept_dirs = []
            for d in dirs:
                rel_d = f"{rel_root_posix}/{d}" if rel_root_posix else d
                if not should_exclude(rel_d, d, True, ignore_patterns):
                    kept_dirs.append(d)
            dirs[:] = kept_dirs

            for fn in files:
                rel_f = f"{rel_root_posix}/{fn}" if rel_root_posix else fn
                if should_exclude(rel_f, fn, False, ignore_patterns):
                    continue
                full_path = root_path / fn
                if full_path.is_file():
                    zf.write(full_path, arcname=rel_f)
                    file_count += 1

    return buf.getvalue(), file_count


# ============================================================================
# Subcommand Handlers
# ============================================================================

def cmd_login(args) -> int:
    url = (args.url or os.environ.get("TIKTAK_URL") or DEFAULT_URL).rstrip("/")
    key = (args.key or os.environ.get("TIKTAK_API_KEY") or "").strip()
    if not key:
        print("Error: Provide --key tk_live_... (or set TIKTAK_API_KEY).", file=sys.stderr)
        return 1

    status, data = api_request(url, key, "whoami", method="GET")
    if not data.get("success"):
        emit(data, args.json)
        return 1

    save_config(url, key)
    result = {
        "success": True,
        "config_path": str(CONFIG_PATH),
        "url": url,
        "user": data.get("user"),
    }
    emit(result, args.json, [
        f"Logged in to {url} as {data['user'].get('username')} ({data['user'].get('name')})",
        f"Credentials saved to {CONFIG_PATH}",
    ])
    return 0


def cmd_whoami(args) -> int:
    url, key = require_auth(args)
    _, data = api_request(url, key, "whoami", method="GET")
    if not data.get("success"):
        emit(data, args.json)
        return 1
    u = data.get("user", {})
    emit(data, args.json, [
        f"Server:   {url}",
        f"Teacher:  {u.get('name')} ({u.get('username')})",
        f"Key:      {u.get('key_label') or u.get('auth_type')}",
    ])
    return 0


def cmd_list(args) -> int:
    url, key = require_auth(args)
    _, data = api_request(
        url, key, "list_resources", method="GET",
        query={"type": args.type, "search": args.search},
    )
    if not data.get("success"):
        emit(data, args.json)
        return 1
    lines = [f"Found {data.get('count', 0)} resource(s):"]
    for r in data.get("resources", []):
        lines.append(f"  {r['code']:<16} [{r['type']:<8}] {r['title']} -> {r['url']}")
    emit(data, args.json, lines)
    return 0


def cmd_get(args) -> int:
    url, key = require_auth(args)
    _, data = api_request(url, key, "get_resource", method="GET", query={"code": args.code})
    if not data.get("success"):
        emit(data, args.json)
        return 1
    r = data.get("resource", {})
    lines = [
        f"Code:   {r.get('code')} ({r.get('type')})",
        f"Title:  {r.get('title')}",
        f"URL:    {r.get('url')}",
    ]
    if r.get("site_url"):
        lines.append(f"Site:   {r.get('site_url')}")
    if "site_summary" in r:
        s = r["site_summary"]
        lines.append(f"Files:  {s.get('total_files', 0)} ({s.get('total_size_formatted', '0 B')})")
    if "files" in r:
        lines.append(f"Files:  {len(r['files'])}")
    emit(data, args.json, lines)
    return 0


def cmd_create(args) -> int:
    url, key = require_auth(args)
    body = {
        "type": args.type,
        "if_exists": "update" if args.upsert else "error",
    }
    if args.code:
        body["code"] = args.code
    if args.title:
        body["title"] = args.title
    if args.dest_url:
        body["content_link"] = args.dest_url
    if args.text is not None:
        body["content_text"] = args.text
    elif args.text_file:
        body["content_text"] = Path(args.text_file).read_text(encoding="utf-8")
    if args.links_json:
        body["links"] = json.loads(args.links_json)
    if args.cards_json:
        body["cards"] = json.loads(args.cards_json)
    if args.expiry:
        body["expiry_preset"] = args.expiry
    if args.custom_expiry:
        body["expiry_preset"] = "custom"
        body["custom_expiry"] = args.custom_expiry

    _, data = api_request(url, key, "create_resource", method="POST", json_body=body)
    if not data.get("success"):
        emit(data, args.json)
        return 1

    r = data.get("resource", {})
    lines = [
        f"Created [{r.get('type')}] code: {r.get('code')}",
        f"URL:  {r.get('url')}",
    ]
    if r.get("site_url"):
        lines.append(f"Site: {r.get('site_url')}")
    emit(data, args.json, lines)
    return 0


def cmd_update(args) -> int:
    url, key = require_auth(args)
    body = {"code": args.code}
    if args.title is not None:
        body["title"] = args.title
    if args.new_code:
        body["new_code"] = args.new_code
    if args.dest_url is not None:
        body["content_link"] = args.dest_url
    if args.text is not None:
        body["content_text"] = args.text
    elif args.text_file:
        body["content_text"] = Path(args.text_file).read_text(encoding="utf-8")
    if args.links_json:
        body["links"] = json.loads(args.links_json)
    if args.cards_json:
        body["cards"] = json.loads(args.cards_json)
    if args.expiry:
        body["expiry_preset"] = args.expiry
    if args.extend_hours:
        body["extend_hours"] = args.extend_hours

    _, data = api_request(url, key, "update_resource", method="POST", json_body=body)
    if not data.get("success"):
        emit(data, args.json)
        return 1
    r = data.get("resource", {})
    emit(data, args.json, [f"Updated {r.get('code')}: {r.get('url')}"])
    return 0


def cmd_delete(args) -> int:
    url, key = require_auth(args)
    body = {
        "code": args.code,
        "delete_site_files": bool(args.delete_site_files),
    }
    _, data = api_request(url, key, "delete_resource", method="POST", json_body=body)
    if not data.get("success"):
        emit(data, args.json)
        return 1
    emit(data, args.json, [f"Deleted resource {args.code}"])
    return 0


def cmd_deploy(args) -> int:
    url, key = require_auth(args)
    link = {} if args.new else load_project_link()
    target_dir = Path(args.directory or link.get("dir") or ".").resolve()

    if not target_dir.exists():
        emit({"success": False, "error": f"Path not found: {target_dir}"}, args.json)
        return 1

    code = (args.code or link.get("code") or "").strip().upper()
    fields = [
        ("create_if_missing", "1"),
        ("clean", "1" if args.clean else "0"),
    ]
    if code:
        fields.append(("code", code))
    if args.title:
        fields.append(("title", args.title))
    if args.subfolder:
        fields.append(("subfolder", args.subfolder))
    if args.expiry:
        fields.append(("expiry_preset", args.expiry))

    if target_dir.is_file():
        mime = mimetypes.guess_type(target_dir.name)[0] or "application/octet-stream"
        files = [("files", target_dir.name, target_dir.read_bytes(), mime)]
        fields.append(("paths[]", target_dir.name))
    else:
        zip_bytes, count = zip_directory(target_dir, args.exclude or [])
        if count == 0:
            emit({"success": False, "error": f"No deployable files found in {target_dir}"}, args.json)
            return 1
        files = [("archive", "deploy.zip", zip_bytes, "application/zip")]

    _, data = api_request(url, key, "deploy_site", method="POST", multipart=(fields, files))
    if not data.get("success"):
        emit(data, args.json)
        return 1

    if args.save_link and data.get("code"):
        rel_dir = args.directory or "."
        save_project_link(data["code"], "hosting", rel_dir)

    lines = [
        f"Deployed {data.get('files_deployed', 0)} file(s) ({data.get('total_bytes_formatted', '0 B')}) to {data.get('code')}",
        f"Gateway: {data.get('url')}",
        f"Live:    {data.get('site_url')}",
    ]
    emit(data, args.json, lines)
    return 0


def cmd_site_ls(args) -> int:
    url, key = require_auth(args)
    _, data = api_request(url, key, "site_file", method="GET", query={"code": args.code, "op": "list"})
    if not data.get("success"):
        emit(data, args.json)
        return 1
    s = data.get("summary", {})
    lines = [f"Site {data['code']} ({s.get('total_files', 0)} files, {s.get('total_size_formatted', '0 B')}):"]
    for f in s.get("files", []):
        tag = "[DIR] " if f.get("is_dir") else f"({f.get('size_formatted')}) "
        lines.append(f"  {tag}{f.get('path')}")
    emit(data, args.json, lines)
    return 0


def cmd_site_read(args) -> int:
    url, key = require_auth(args)
    _, data = api_request(
        url, key, "site_file", method="GET",
        query={"code": args.code, "op": "read", "path": args.path},
    )
    if not data.get("success"):
        emit(data, args.json)
        return 1
    if args.json:
        emit(data, True)
    else:
        print(data.get("content", ""), end="")
    return 0


def cmd_site_write(args) -> int:
    url, key = require_auth(args)
    if args.file:
        raw = Path(args.file).read_bytes()
        content = base64.b64encode(raw).decode("ascii")
        encoding = "base64"
    elif args.content is not None:
        content = args.content
        encoding = "utf8"
    else:
        content = sys.stdin.read()
        encoding = "utf8"

    _, data = api_request(
        url, key, "site_file", method="POST",
        json_body={
            "code": args.code,
            "op": "write",
            "path": args.path,
            "content": content,
            "encoding": encoding,
        },
    )
    if not data.get("success"):
        emit(data, args.json)
        return 1
    emit(data, args.json, [f"Wrote {args.path} ({data.get('size')} bytes) to {args.code}"])
    return 0


def cmd_site_rm(args) -> int:
    url, key = require_auth(args)
    _, data = api_request(
        url, key, "site_file", method="POST",
        json_body={"code": args.code, "op": "delete", "path": args.path},
    )
    if not data.get("success"):
        emit(data, args.json)
        return 1
    emit(data, args.json, [f"Deleted {args.path} from {args.code}"])
    return 0


def cmd_upload(args) -> int:
    url, key = require_auth(args)
    fields = [
        ("type", args.type),
        ("create_if_missing", "1" if (args.create or not args.code) else "0"),
        ("pin", "1" if args.pin else "0"),
    ]
    if args.code:
        fields.append(("code", args.code.upper()))
    if args.title:
        fields.append(("title", args.title))
    if args.expiry:
        fields.append(("expiry_preset", args.expiry))

    files_payload = []
    for fp in args.files:
        p = Path(fp)
        if not p.is_file():
            emit({"success": False, "error": f"File not found: {fp}"}, args.json)
            return 1
        mime = mimetypes.guess_type(p.name)[0] or "application/octet-stream"
        files_payload.append(("files[]", p.name, p.read_bytes(), mime))

    _, data = api_request(url, key, "upload_files", method="POST", multipart=(fields, files_payload))
    if not data.get("success"):
        emit(data, args.json)
        return 1

    lines = [
        f"Uploaded {data.get('uploaded_count', 0)} file(s) to [{data.get('type')}] {data.get('code')}",
        f"URL: {data.get('url')}",
    ]
    for f in data.get("files", []):
        lines.append(f"  - {f['filename']} ({f['size_formatted']}) -> {f['download_url']}")
    emit(data, args.json, lines)
    return 0


def build_parser() -> argparse.ArgumentParser:
    p = argparse.ArgumentParser(prog="tiktak", description="TikTak Agent CLI")
    p.add_argument("--url", help=f"TikTak server URL (default: {DEFAULT_URL})")
    p.add_argument("--key", help="TikTak API key (tk_live_...)")
    p.add_argument("--json", action="store_true", help="Output raw JSON")

    sub = p.add_subparsers(dest="command", required=True)

    # login
    s = sub.add_parser("login", help="Verify and save TikTak server URL & API key")
    s.add_argument("--url", dest="url", help=f"TikTak server URL (default: {DEFAULT_URL})")
    s.add_argument("--key", dest="key", help="TikTak API key (tk_live_...)")
    s.set_defaults(func=cmd_login)

    # whoami
    s = sub.add_parser("whoami", help="Verify connection and show teacher info")
    s.set_defaults(func=cmd_whoami)

    # list
    s = sub.add_parser("list", help="List resources")
    s.add_argument("--type", choices=["hosting", "redirect", "text", "links", "files", "course"])
    s.add_argument("--search", help="Filter by code or title")
    s.set_defaults(func=cmd_list)

    # get
    s = sub.add_parser("get", help="Get details of a resource by code")
    s.add_argument("code")
    s.set_defaults(func=cmd_get)

    # create
    s = sub.add_parser("create", help="Create a new TikTak resource")
    s.add_argument("--type", required=True, choices=["hosting", "redirect", "text", "links", "files", "course"])
    s.add_argument("--code", help="Custom access code (1-32 chars: A-Z, 0-9, -)")
    s.add_argument("--title", help="Resource title")
    s.add_argument("--dest-url", "--target-url", dest="dest_url", help="Destination URL (for redirect)")
    s.add_argument("--text", help="Text content (for text/hosting)")
    s.add_argument("--text-file", help="Read text content from file")
    s.add_argument("--links-json", help='JSON array of [{"title":"...","url":"..."}] (for links)')
    s.add_argument("--cards-json", help='JSON array of [{"title":"...","url":"...","icon":"...","desc":"..."}] (for course)')
    s.add_argument("--expiry", choices=["never", "1h", "6h", "24h", "3d", "7d", "30d"])
    s.add_argument("--custom-expiry", help="Custom expiry datetime (YYYY-MM-DD HH:MM:SS)")
    s.add_argument("--upsert", action="store_true", help="Update existing resource if code already exists")
    s.set_defaults(func=cmd_create)

    # update
    s = sub.add_parser("update", help="Update an existing resource")
    s.add_argument("code")
    s.add_argument("--title")
    s.add_argument("--new-code")
    s.add_argument("--dest-url", dest="dest_url")
    s.add_argument("--text")
    s.add_argument("--text-file")
    s.add_argument("--links-json")
    s.add_argument("--cards-json")
    s.add_argument("--expiry", choices=["never", "1h", "6h", "24h", "3d", "7d", "30d"])
    s.add_argument("--extend-hours", type=int)
    s.set_defaults(func=cmd_update)

    # delete
    s = sub.add_parser("delete", help="Delete a resource by code")
    s.add_argument("code")
    s.add_argument("--delete-site-files", action="store_true", help="Also remove sites/{code}/ files for hosting")
    s.set_defaults(func=cmd_delete)

    # deploy
    s = sub.add_parser("deploy", help="Zip and deploy a local folder (or single file) to a micro-hosting site")
    s.add_argument("directory", nargs="?", default=None, help="Folder or file to deploy (default: .)")
    s.add_argument("--code", help="Target access code (auto-creates if missing; auto-generated if omitted)")
    s.add_argument("--title", help="Site title")
    s.add_argument("--clean", action="store_true", help="Remove existing site files before deploying")
    s.add_argument("--subfolder", help="Deploy into a subfolder inside sites/{code}/")
    s.add_argument("--expiry", choices=["never", "1h", "6h", "24h", "3d", "7d", "30d"])
    s.add_argument("--exclude", action="append", default=[], help="Extra glob pattern to exclude")
    s.add_argument("--save-link", action="store_true", help="Save non-secret .tiktak.json in current folder")
    s.add_argument("--new", action="store_true", help="Ignore existing .tiktak.json and create a new resource")
    s.set_defaults(func=cmd_deploy)

    # site-ls / site-read / site-write / site-rm
    s = sub.add_parser("site-ls", help="List files inside a micro-hosting site")
    s.add_argument("code")
    s.set_defaults(func=cmd_site_ls)

    s = sub.add_parser("site-read", help="Read a file from a micro-hosting site")
    s.add_argument("code")
    s.add_argument("path")
    s.set_defaults(func=cmd_site_read)

    s = sub.add_parser("site-write", help="Write/update a single file in a micro-hosting site")
    s.add_argument("code")
    s.add_argument("path")
    s.add_argument("--file", help="Local file to upload")
    s.add_argument("--content", help="Inline text content")
    s.set_defaults(func=cmd_site_write)

    s = sub.add_parser("site-rm", help="Delete a file or directory inside a micro-hosting site")
    s.add_argument("code")
    s.add_argument("path")
    s.set_defaults(func=cmd_site_rm)

    # upload
    s = sub.add_parser("upload", help="Upload files to a File Console (files) or Course Hub (course)")
    s.add_argument("files", nargs="+", help="Local file path(s) to upload")
    s.add_argument("--code", help="Target resource code (auto-created if omitted or --create)")
    s.add_argument("--type", choices=["files", "course"], default="files")
    s.add_argument("--title", help="Title if creating a new resource")
    s.add_argument("--expiry", choices=["never", "1h", "6h", "24h", "3d", "7d", "30d"])
    s.add_argument("--pin", action="store_true", help="Pin uploaded file(s) to top")
    s.add_argument("--create", action="store_true", help="Create resource if code does not exist yet")
    s.set_defaults(func=cmd_upload)

    return p


def main() -> int:
    parser = build_parser()
    # Allow global flags (--json, --url, --key) to be placed either before OR after the subcommand
    argv = sys.argv[1:]
    global_flags = []
    rest = []
    i = 0
    while i < len(argv):
        tok = argv[i]
        if tok == "--json":
            global_flags.append(tok)
            i += 1
        elif tok in ("--url", "--key") and i + 1 < len(argv) and (len(rest) == 0 or rest[0] != "login"):
            global_flags.extend([tok, argv[i + 1]])
            i += 2
        else:
            rest.append(tok)
            i += 1

    args = parser.parse_args(global_flags + rest)
    return args.func(args)


if __name__ == "__main__":
    sys.exit(main())
