<?php

return [
    // Driver "fake" untuk demo offline dan "http" untuk FastAPI.
    'driver' => env('AGENT_DRIVER', 'fake'),
    'url' => env('AGENT_URL', ''),
    'token' => env('AGENT_TOKEN', ''),
    'timeout' => (int) env('AGENT_TIMEOUT', 10),

    // Agen Python yang dibundel di aplikasi desktop (lihat AgentLauncher).
    'bin' => env('AGENT_BIN', ''),
    'port' => (int) env('AGENT_PORT', 8765),
    // Samakan dengan hasil smoke test agen (LLM_TOOL_MODE di gmail-agent/.env).
    'llm_tool_mode' => env('AGENT_LLM_TOOL_MODE', 'json'),

    // `composer run dev` ikut menyalakan server agen Python (gmail-agent/.venv) bila driver http.
    'dev_command' => (bool) env('AGENT_DEV_COMMAND', true),

    // Batas jumlah thread per batch (sama dengan MAX_BATCH di agen Python).
    'max_threads' => 10,

    'fake' => [
        // Lama tiap tahap simulasi (queued, scanning, classifying, drafting, executing).
        'step_seconds' => 2,
    ],
];
