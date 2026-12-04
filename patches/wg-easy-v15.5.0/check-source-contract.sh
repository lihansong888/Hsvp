#!/usr/bin/env bash
set -euo pipefail

ROOT="${1:-.}"
cd "$ROOT"

require() {
  local file="$1"
  local needle="$2"
  if ! grep -Fq "$needle" "$file"; then
    echo "FAIL: expected source contract missing: $file :: $needle" >&2
    exit 1
  fi
  echo "OK: $file :: $needle"
}

require src/server/database/repositories/client/schema.ts "privateKey: text('private_key').notNull()"
require src/server/database/repositories/client/schema.ts "preSharedKey: text('pre_shared_key').notNull()"
require src/server/database/repositories/client/types.ts "export const ClientCreateSchema = z.object({"
require src/server/database/repositories/client/types.ts "name: name,"
require src/server/database/repositories/client/types.ts "expiresAt: expiresAt,"
require src/server/database/repositories/client/service.ts "async createFromExisting({"
require src/server/database/repositories/client/service.ts "const ipv4Address = nextIP(4, ipv4Cidr, clients);"
require src/server/database/repositories/client/service.ts "const ipv6Address = nextIP(6, ipv6Cidr, clients);"
require src/server/utils/wgHelper.ts 'PresharedKey = ${client.preSharedKey}'
require src/server/utils/wgHelper.ts 'PrivateKey = ${client.privateKey}'
require src/server/utils/WireGuard.ts "await this.#syncWireguardConfig(wgInterface);"
require 'src/server/api/client/[clientId]/configuration.get.ts' 'WireGuard.getClientConfiguration({ clientId })'
require 'src/server/api/client/[clientId]/qrcode.svg.get.ts' 'WireGuard.getClientQRCodeSVG({ clientId })'
require 'src/server/api/client/[clientId]/generateOneTimeLink.post.ts' 'Database.oneTimeLinks.generate(clientId)'
require 'src/server/routes/cnf/[oneTimeLink].ts' 'WireGuard.getClientConfiguration({'

echo "PASS: v15.5.0 device-held-key source contract matches the audited baseline."
echo "This is an audit gate only; it does not implement or deploy the device-held-key patch."
