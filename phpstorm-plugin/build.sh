#!/usr/bin/env bash
set -euo pipefail

if [[ $# != 1 ]]; then
    echo "Usage: bash phpstorm-plugin/build.sh /path/to/PhpStorm" >&2
    exit 2
fi

ide=$(cd -- "$1" && pwd)
cd -- "$(dirname -- "${BASH_SOURCE[0]}")"
if [[ ! -f "$ide/plugins/php-impl/lib/php-openapi.jar" ||
      ! -f "$ide/plugins/jcef-plugin/lib/modules/intellij.platform.ui.jcef.jar" ]]; then
    echo "Pass the PhpStorm 2026.3 installation directory." >&2
    exit 2
fi

mkdir -p build
stage=$(mktemp -d "$PWD/build/stage.XXXXXXXX")
trap 'rm -rf -- "$stage"' EXIT

classpath="$ide/lib/*:$ide/plugins/php-impl/lib/*:$ide/plugins/jcef-plugin/lib/modules/*"
mkdir -p "$stage/classes" "$stage/tests" "$stage/PHPCallGraph/lib"
javac --release 21 -encoding UTF-8 -proc:none -cp "$classpath" -d "$stage/classes" src/pcg/ide/*.java
javac --release 21 -encoding UTF-8 -cp "$stage/classes" -d "$stage/tests" tests/pcg/ide/*.java
java -cp "$stage/classes:$stage/tests" pcg.ide.GraphTargetTest
java -cp "$stage/classes:$stage/tests" pcg.ide.GraphSourceTest

jar --create --file "$stage/PHPCallGraph/lib/php-call-graph.jar" \
    -C "$stage/classes" . -C resources META-INF
jar --create --no-manifest --file "$stage/php-call-graph-phpstorm.zip" -C "$stage" PHPCallGraph
mv -- "$stage/php-call-graph-phpstorm.zip" build/
printf '%s\n' "$PWD/build/php-call-graph-phpstorm.zip"
