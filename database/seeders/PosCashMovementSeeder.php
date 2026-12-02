<?php

namespace Database\Seeders;

use App\Models\PosCashMovement;
use App\Models\PosSession;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class PosCashMovementSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local')) {
            throw new RuntimeException('The POS cash movement seeder can only run when APP_ENV=local.');
        }

        DB::transaction(function (): void {
            PosSession::query()
                ->where('status', 'open')
                ->each(function (PosSession $session): void {
                    $this->seedMovement($session, 'cash_in', '10000.00', 'Local demo cash float');
                    $this->seedMovement($session, 'cash_out', '2500.00', 'Local demo cash expense');
                });
        });
    }

    private function seedMovement(PosSession $session, string $direction, string $amount, string $reason): void
    {
        $idempotencyHash = hash('sha256', "local-demo-{$direction}-{$session->getKey()}");
        PosCashMovement::query()->firstOrCreate(
            [
                'shop_id' => $session->shop_id,
                'pos_session_id' => $session->getKey(),
                'recorded_by' => $session->user_id,
                'idempotency_hash' => $idempotencyHash,
            ],
            [
                'direction' => $direction,
                'amount' => $amount,
                'reason' => $reason,
                'request_hash' => hash('sha256', "{$direction}|{$amount}|{$reason}"),
                'recorded_at' => now(),
            ],
        );
    }
}
