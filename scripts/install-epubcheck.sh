#!/usr/bin/env bash
set -euo pipefail

# ==========================================================
#        EPUBCheck for the EPUB editor (BooksBundle README §6.13)
# ==========================================================
# Pinned release: to update, set the version and the SHA-256 of its zip (the "digest" GitHub shows for the asset:
# gh api repos/w3c/epubcheck/releases/latest --jq '.assets[] | {name, digest}'), then run this script again.
EPUBCHECK_VERSION="5.4.0"
EPUBCHECK_SHA256="33350c61038e71dfb3d45a76aed04bf5481e6d5500cb780f6e98db8bbd15a28c"
EPUBCHECK_URL="https://github.com/w3c/epubcheck/releases/download/v${EPUBCHECK_VERSION}/epubcheck-${EPUBCHECK_VERSION}.zip"
# Each version in its own folder, /opt/epubcheck a link to the current one: BOOKS_EPUBCHECK_JAR keeps its default,
# /opt/epubcheck/epubcheck.jar, across updates
INSTALL_ROOT="/opt"
LINK="$INSTALL_ROOT/epubcheck"
TARGET="$INSTALL_ROOT/epubcheck-$EPUBCHECK_VERSION"
# A headless Java runtime (no X11 libraries): EPUBCheck 5 needs Java 8 or later
JAVA_PACKAGE="openjdk-21-jre-headless"
# The user of PHP-FPM and of the Messenger workers, which run EPUBCheck
RUN_USER="www-data"
# ==========================================================

usage() {
  cat <<EOF
Usage: sudo $0

Installs a headless Java runtime ($JAVA_PACKAGE) when no java is found, and EPUBCheck $EPUBCHECK_VERSION in
$TARGET (the zip of the GitHub release, its SHA-256 checked), with $LINK pointing to it.
Idempotent: run it again at any time; after changing EPUBCHECK_VERSION and EPUBCHECK_SHA256 it switches to the
new version and removes the older ones.
EOF
}

die() {
  echo "[ERROR] $*" >&2
  exit 1
}

case "${1:-}" in
  -h|--help)
    usage
    exit 0
    ;;
  "")
    ;;
  *)
    usage >&2
    exit 1
    ;;
esac

[ "$EUID" -eq 0 ] || die "Run this script with sudo or as root."

echo "=========================================================="
echo "        EPUBCheck $EPUBCHECK_VERSION (EPUB editor)"
echo "=========================================================="

# 1. Java
if command -v java >/dev/null 2>&1 && java -version >/dev/null 2>&1; then
  echo "==> Java is already installed: $(java -version 2>&1 | head -n 1) ($(readlink -f "$(command -v java)"))"
else
  echo "==> Installing $JAVA_PACKAGE..."
  apt-get update -qq
  apt-get install -y -qq --no-install-recommends "$JAVA_PACKAGE" >/dev/null
  echo " - $(java -version 2>&1 | head -n 1)"
fi

# 2. EPUBCheck
if [ -f "$TARGET/epubcheck.jar" ] && [ -d "$TARGET/lib" ]; then
  echo "==> EPUBCheck $EPUBCHECK_VERSION is already in $TARGET."
else
  for tool in curl unzip sha256sum; do
    if ! command -v "$tool" >/dev/null 2>&1; then
      apt-get update -qq
      apt-get install -y -qq curl unzip coreutils >/dev/null
      break
    fi
  done

  WORK_DIR="$(mktemp -d)"
  trap 'rm -rf "$WORK_DIR"' EXIT
  echo "==> Downloading $EPUBCHECK_URL..."
  curl -fsSL "$EPUBCHECK_URL" -o "$WORK_DIR/epubcheck.zip"

  echo "==> Checking its SHA-256..."
  echo "$EPUBCHECK_SHA256  $WORK_DIR/epubcheck.zip" | sha256sum -c --quiet - \
    || die "The SHA-256 of the downloaded zip is not $EPUBCHECK_SHA256: nothing was installed."

  mkdir "$WORK_DIR/unpacked"
  unzip -q "$WORK_DIR/epubcheck.zip" -d "$WORK_DIR/unpacked"
  # The jar and its lib/ folder (its manifest's class path), wherever the zip puts them
  JAR="$(find "$WORK_DIR/unpacked" -maxdepth 3 -type f -name epubcheck.jar | head -n 1)"
  [ -n "$JAR" ] || die "No epubcheck.jar in the zip."
  SOURCE_DIR="$(dirname "$JAR")"
  [ -d "$SOURCE_DIR/lib" ] || die "No lib/ folder next to epubcheck.jar in the zip."

  rm -rf "$TARGET"
  mv "$SOURCE_DIR" "$TARGET"
  chown -R root:root "$TARGET"
  chmod -R u=rwX,go=rX "$TARGET"
  echo " - Installed in $TARGET"
fi

# 3. Check, before the link moves to it: the user of PHP-FPM and of the workers runs it (a version that does not run
#    leaves the link, and the version it points to, as they were)
echo "==> Running it as $RUN_USER..."
if id -u "$RUN_USER" >/dev/null 2>&1; then
  VERSION_LINE="$(runuser -u "$RUN_USER" -- java -jar "$TARGET/epubcheck.jar" --version 2>&1 | head -n 1 || true)"
else
  VERSION_LINE="$(java -jar "$TARGET/epubcheck.jar" --version 2>&1 | head -n 1 || true)"
fi
case "$VERSION_LINE" in
  *"$EPUBCHECK_VERSION"*) echo " - $VERSION_LINE" ;;
  *) die "EPUBCheck does not run: ${VERSION_LINE:-no output}" ;;
esac

# 4. The link to the current version, replaced in one rename
if [ -L "$LINK" ] && [ "$(readlink "$LINK")" = "$TARGET" ]; then
  echo "==> $LINK already points to $TARGET."
else
  if [ -e "$LINK" ] && [ ! -L "$LINK" ]; then
    BACKUP="$LINK.manual-$(date +%Y%m%d-%H%M%S)"
    mv "$LINK" "$BACKUP"
    echo " - [WARNING] $LINK was a folder of its own: moved to $BACKUP"
  fi
  # -f -n: a link left by an interrupted run is replaced, never followed
  ln -sfn "$TARGET" "$LINK.new"
  mv -Tf "$LINK.new" "$LINK"
  echo "==> $LINK -> $TARGET"
fi

# 5. Older versions, only the folders this script makes (epubcheck-<version>); a run in progress keeps its open
#    files until it ends
for old in "$INSTALL_ROOT"/epubcheck-[0-9]*; do
  if [ -d "$old" ] && [ ! -L "$old" ] && [ "$old" != "$TARGET" ]; then
    rm -rf "$old"
    echo " - Removed $old"
  fi
done

JAVA_PATH="$(command -v java)"
echo ""
echo "=========================================================="
echo " Done: EPUBCheck $EPUBCHECK_VERSION in $LINK/epubcheck.jar, Java in $JAVA_PATH."
if [ "$JAVA_PATH" != "/usr/bin/java" ]; then
  echo " [WARNING] Java is not /usr/bin/java, the default of the application: set"
  echo "   BOOKS_EPUBCHECK_JAVA=$JAVA_PATH"
  echo " in .env.local."
fi
echo " The runs are made by the worker of the books_editor queue (scripts/supervisor/programs.list,"
echo " sudo scripts/setup-supervisor.sh)."
echo "=========================================================="
