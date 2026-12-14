<?php

namespace Tests\Feature;

use App\Services\Agent\FakeAgentClient;

/** Agen tiruan yang mengetahui alamat Gmail yang terhubung. */
class ConnectedGmailAgentClient extends FakeAgentClient
{
    public function getGmailStatus(int $userId): array
    {
        return ['status' => 'connected', 'email' => 'mahasiswa@gmail.test'];
    }
}
