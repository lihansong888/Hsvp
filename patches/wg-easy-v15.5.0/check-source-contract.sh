#!/usr/bin/env bash
set -euo pipefail

ROOT="${1:-.}"
cd "$ROOT"

require() {
  local file="$1"
  local needle="$2"
  if ! grep -Fq "$needle" "$file"; then
    echo "FAIL: expected patched source contract missing: $file :: $needle" >&2
    exit 1
  fi
  echo "OK: $file :: $needle"
}

require src/server/database/repositories/client/schema.ts "keyMode: text('key_mode')."
require src/server/database/repositories/client/types.ts "export const DeviceHeldClientCreateSchema = z.object({"
require src/server/database/repositories/client/service.ts "async createDeviceHeldKey({ name, publicKey }: DeviceHeldClientCreateType)"
require src/server/database/repositories/client/service.ts "keyMode: 'device'"
require src/server/database/repositories/client/service.ts "privateKey: '',"
require src/server/database/repositories/client/service.ts "const existingClient = clients.find("
require src/server/database/repositories/client/service.ts "created: false,"
require src/server/database/repositories/client/service.ts "created: true, wasEnabled: false"
require src/server/api/provisioning/clients/index.post.ts "Database.clients.createDeviceHeldKey(input)"
require src/server/api/provisioning/clients/index.post.ts "await WireGuard.saveConfig()"
require 'src/server/api/provisioning/clients/[clientId].patch.ts' "Database.clients.toggle(clientId, enabled)"
require src/server/utils/provisioningAuth.ts "timingSafeEqual"
require src/server/utils/provisioningAuth.ts "expected.length < 32"
require src/server/utils/config.ts "HSVP_PROVISIONING_TOKEN:"
require src/server/utils/WireGuard.ts "client.keyMode === 'device'"
require 'src/server/api/client/[clientId]/generateOneTimeLink.post.ts' "One-time configuration links are unavailable"
require src/server/database/migrations/0010_device_held_keys.sql "ADD COLUMN key_mode TEXT NOT NULL DEFAULT 'server'"
require src/server/database/migrations/meta/_journal.json '"tag": "0010_device_held_keys"'

echo "PASS: device-held-key backport is applied to the pinned v15.5.0 source."
