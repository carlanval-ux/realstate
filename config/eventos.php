<?php

/*
| Inbound cross-system events (POST /api/v1/eventos, docs/clarto/captacion-ghl.md). OFF while `kids` is empty.
| EVENTOS_KIDS is JSON: {"<kid>": {"secret": "<hmac secret>", "team_id": 1}} — one entry per (sender, tenant); two kids
| of the same tenant may coexist while rotating. Secrets only in the server's .env.
*/

return [
    'kids' => (array) (json_decode((string) env('EVENTOS_KIDS', '[]'), true) ?: []),
    'window' => 300,        // seconds of clock skew accepted on Teleco-Signature t=
    'max_bytes' => 65536,
];
