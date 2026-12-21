#!/usr/bin/env sh
# Fetches the PHP source of the PAM runtime classes (Pam\Http\Server and
# Pam\Http\Response, which PAM compiles into its binary) for PHPStan.
set -eu
ref="${PAM_RUNTIME_REF:-v2.2.42}"
dir="$(cd "$(dirname "$0")/../.." && pwd)/.pam-runtime"
mkdir -p "$dir"
curl --proto '=https' --tlsv1.2 -fsSL \
    "https://raw.githubusercontent.com/push-in/pam/${ref}/runtime/bootstrap.php" \
    -o "$dir/bootstrap.php"
printf '%s\n' "$ref" > "$dir/REF"
echo "PAM runtime source ${ref} in ${dir}"
