---
name: tiktak-deploy
description: >-
  Connect to TikTak (tik.tak.md) to create, update, inspect, and deploy resources
  directly from any project: micro-hosting web directories (HTML/CSS/JS/PHP),
  file consoles, course hubs, link lists, shared notes, and short redirects.
  Use whenever the user asks to deploy, host, publish, upload, or share a project,
  folder, files, links, notes, or course materials to TikTak.
---

# TikTak Direct Agent Deploy

Use the bundled zero-dependency Python 3 CLI ([tiktak.py](./scripts/tiktak.py), located alongside this `SKILL.md` in `scripts/tiktak.py`) to interact directly with the user's TikTak platform (`https://tik.tak.md` by default, or any configured TikTak URL).

Always pass `--json` when invoking the CLI so responses are structured and reliable to parse. Replace `<SKILL_DIR>` below with the directory containing this `SKILL.md` (typically `~/.gemini/config/skills/tiktak-deploy`).

## Step 1: Verify Connection

Before creating or deploying anything, check authentication:

```bash
python "<SKILL_DIR>/scripts/tiktak.py" whoami --json
```

- If it returns `needs_login: true` or `401 Unauthorized`, **do NOT ask the user to paste secrets into project files**. Ask the user to:
  1. Open their TikTak Professor Dashboard → click **🤖 Agent API** → **Generate Key**.
  2. Run the displayed one-time `login` command in their terminal (saves credentials to `~/.tiktak/config.json`).
- Once verified, proceed immediately.

## Step 2: Choose the Right Resource Type & Command

### 1. Micro-Hosting a Project (`hosting`) — Most Common
Deploy a local folder (HTML/CSS/JS/PHP, static build output like `dist/`, or current directory `.`) in one atomic call:

```bash
python "<SKILL_DIR>/scripts/tiktak.py" deploy ./dist --code MY-APP --title "My Project" --clean --save-link --json
```

- Omit `--code` to auto-generate a random 6-character code, or specify a custom code (`1–32` chars: `A–Z`, `0–9`, internal `-`).
- If `.tiktak.json` already exists in the project root, `deploy` automatically updates the linked micro-site code unless `--new` is passed.
- `.git`, `node_modules`, `.venv`, `.env*`, `__pycache__`, and patterns in `.tiktakignore` are excluded automatically.
- For single-file tweaks without re-uploading the whole project:
  - `site-ls CODE --json`
  - `site-read CODE index.php --json`
  - `site-write CODE index.php --file ./index.php --json`
  - `site-rm CODE old-file.js --json`

### 2. Uploading Files to a File Console (`files`) or Course Hub (`course`)
```bash
python "<SKILL_DIR>/scripts/tiktak.py" upload ./worksheet.pdf ./starter.zip --type files --code LAB-1 --title "Lab 1 Materials" --create --pin --json
```

### 3. Creating Other Resource Types (`redirect`, `text`, `links`, `course`)
- **Redirect**:
  ```bash
  python "<SKILL_DIR>/scripts/tiktak.py" create --type redirect --code SLIDES-1 --title "Week 1 Slides" --dest-url "https://..." --json
  ```
- **Shared Note (`text`)**:
  ```bash
  python "<SKILL_DIR>/scripts/tiktak.py" create --type text --code NOTES-1 --title "Class Notes" --text-file ./notes.md --json
  ```
- **Link List (`links`)**:
  ```bash
  python "<SKILL_DIR>/scripts/tiktak.py" create --type links --code WEEK-1 --title "Week 1 Links" --links-json '[{"title":"Quiz","url":"QUIZ-1"},{"title":"Docs","url":"https://..."}]' --json
  ```
- **Course Hub (`course`)**:
  ```bash
  python "<SKILL_DIR>/scripts/tiktak.py" create --type course --code CS-101 --title "CS 101 Hub" --cards-json '[{"title":"Lab 1","url":"LAB-1","icon":"🧪","desc":"Starter kit"}]' --json
  ```
  Then attach downloadable files with `upload ... --code CS-101 --type course`.

### 4. Inspecting, Updating, or Deleting Resources
- `list [--type hosting] [--search query] --json`
- `get CODE --json`
- `update CODE [--title "..."] [--new-code "..."] [--cards-json '...'] [--extend-hours 2] --json`
- `delete CODE [--delete-site-files] --json`

## Step 3: Report Live URLs & Verify

After deploying or creating a resource, always return:
1. The **Access Code** (`CODE`)
2. The **Student Gateway URL** (`https://tik.tak.md/code=CODE`)
3. For micro-hosting, the **Direct Live Site URL** (`https://tik.tak.md/sites/CODE/`) and count of deployed files.
4. Confirm there is an `index.php` or `index.html` in the returned `summary.has_index` for micro-hosting sites; warn the user if neither exists at the root of the deployed folder.
