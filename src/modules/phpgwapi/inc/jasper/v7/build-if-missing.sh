#!/bin/bash
set -e

dir=${1:?Jasper v7 directory is required}
marker="$dir/.build-incomplete"

runtime_present() {
    [ -r "$dir/target/classes/JasperEngine.class" ] \
        && [ -r "$dir/target/classes/CustomJasperReport.class" ] \
        && compgen -G "$dir/target/dependency/jasperreports-[0-9]*.jar" > /dev/null
}

if [ ! -e "$marker" ] && runtime_present; then
    echo "JasperReports 7 runtime already exists; skipping build."
    exit 0
fi

settings=()
temporary_settings=
trap 'if [ -n "$temporary_settings" ]; then rm -f -- "$temporary_settings"; fi' EXIT
if [ -n "${JASPER_MAVEN_SETTINGS:-}" ]; then
    if [ ! -r "$JASPER_MAVEN_SETTINGS" ]; then
        echo "JasperReports Maven settings file is not readable." >&2
        exit 1
    fi
    settings=(-s "$JASPER_MAVEN_SETTINGS")
elif [ -n "${https_proxy:-${HTTPS_PROXY:-${http_proxy:-${HTTP_PROXY:-}}}}" ]; then
    temporary_settings=$(mktemp "${TMPDIR:-/tmp}/jasper-maven-settings.XXXXXXXX")
    XDEBUG_MODE=off php "$(dirname "$0")/proxy-settings.php" > "$temporary_settings"
    settings=(-s "$temporary_settings")
    echo "Using proxy environment settings for JasperReports build."
fi

echo "Building JasperReports 7 runtime..."
touch "$marker"
HOME=/tmp mvn -B -Duser.home=/tmp \
    "-Dmaven.repo.local=/tmp/portico-jasper-maven-$(id -u)" \
    "${settings[@]}" -f "$dir/pom.xml" clean package
if ! runtime_present; then
    echo "JasperReports Maven build did not produce the expected runtime." >&2
    exit 1
fi
rm "$marker"
