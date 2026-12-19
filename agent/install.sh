#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
DEST_DIR="${HOME}/.gemini/config/skills/tiktak-deploy"
DEST_SCRIPTS="${DEST_DIR}/scripts"

mkdir -p "${DEST_SCRIPTS}"
cp "${SCRIPT_DIR}/SKILL.md" "${DEST_DIR}/SKILL.md"
cp "${SCRIPT_DIR}/tiktak.py" "${DEST_SCRIPTS}/tiktak.py"
chmod +x "${DEST_SCRIPTS}/tiktak.py"

echo "Installed TikTak global skill to: ${DEST_DIR}"
echo ""
echo "Next step (one-time login):"
echo "  1. Open your TikTak Professor Dashboard -> click 'Agent API' -> Generate Key"
echo "  2. Run:"
echo "     python3 \"${DEST_SCRIPTS}/tiktak.py\" login --url https://tik.tak.md --key tk_live_YOUR_KEY"
