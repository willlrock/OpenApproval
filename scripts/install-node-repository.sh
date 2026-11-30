#!/usr/bin/env bash
set -euo pipefail
verify_nodesource_key() {
    local fingerprint
    fingerprint=$(gpg --batch --show-keys --with-colons "$1" | awk -F: '
        $1 == "pub" { keys++ }
        $1 == "fpr" && !fingerprint { fingerprint=$10 }
        END { if (keys != 1) exit 1; print fingerprint }
    ') || return 1
    [[ "$fingerprint" == 6F71F525282841EEDAF851B42F59B5F99B1BE0B4 ]] || { echo 'NodeSource signing key fingerprint mismatch.' >&2; return 1; }
}

configure_node_repository() {
    [ "$(id -u)" -eq 0 ] || { echo 'Run as root.' >&2; exit 2; }
    arch=$(dpkg --print-architecture)
    [[ "$arch" == amd64 || "$arch" == arm64 ]] || { echo 'Unsupported Node.js architecture.' >&2; exit 2; }
    apt-get install -y curl ca-certificates gnupg
    key_file=$(mktemp)
    binary_key=$(mktemp)
    trap 'rm -f "$key_file" "$binary_key"' EXIT
    curl --proto '=https' --tlsv1.2 -fsSL https://deb.nodesource.com/gpgkey/nodesource-repo.gpg.key -o "$key_file"
    verify_nodesource_key "$key_file"
    gpg --batch --yes --dearmor --output "$binary_key" "$key_file"
    install -D -m 644 "$binary_key" /usr/share/keyrings/teg-nodesource.gpg
    printf 'deb [arch=%s signed-by=/usr/share/keyrings/teg-nodesource.gpg] https://deb.nodesource.com/node_22.x nodistro main\n' "$arch" > /etc/apt/sources.list.d/teg-nodesource.list
    apt-get update
    apt-get install -y nodejs
    node -e 'const [major, minor] = process.versions.node.split(".").map(Number); if (!(major >= 24 || (major === 22 && minor >= 12))) process.exit(1)'
}

if [[ "${BASH_SOURCE[0]}" == "$0" ]]; then configure_node_repository; fi
