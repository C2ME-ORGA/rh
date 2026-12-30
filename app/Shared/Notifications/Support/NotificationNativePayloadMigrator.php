<?php

namespace App\Shared\Notifications\Support;

use Illuminate\Support\Facades\DB;
use JsonException;
use RuntimeException;
use Throwable;

final class NotificationNativePayloadMigrator
{
    public function __construct(
        private readonly NotificationPayloadCipher $cipher,
    ) {}

    public function encryptExistingRows(): void
    {
        $this->transform(encrypt: true);
    }

    public function restorePlaintextRows(): void
    {
        $this->transform(encrypt: false);
    }

    private function transform(bool $encrypt): void
    {
        try {
            DB::transaction(function () use ($encrypt): void {
                $rows = DB::table('notifications')
                    ->select(['id', 'data'])
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                $updates = [];

                foreach ($rows as $row) {
                    $id = $row->id ?? null;
                    $data = $row->data ?? null;

                    if (! is_string($id) || ! is_string($data)) {
                        throw NotificationCryptographicException::invalidEnvelope();
                    }

                    if ($encrypt) {
                        if ($this->cipher->looksLikeEncryptedEnvelope($data)) {
                            $this->cipher->decrypt($data);

                            continue;
                        }

                        $payload = $this->decodePlaintext($data);
                        $updates[] = [
                            'id' => $id,
                            'data' => $this->cipher->encrypt($payload),
                        ];

                        continue;
                    }

                    if (! $this->cipher->looksLikeEncryptedEnvelope($data)) {
                        $this->decodePlaintext($data);

                        continue;
                    }

                    $payload = $this->cipher->decrypt($data);
                    $updates[] = [
                        'id' => $id,
                        'data' => $this->encodePlaintext($payload),
                    ];
                }

                foreach ($updates as $update) {
                    DB::table('notifications')
                        ->where('id', $update['id'])
                        ->update(['data' => $update['data']]);
                }
            });
        } catch (Throwable) {
            throw new RuntimeException('La migration de chiffrement des notifications a échoué.');
        }
    }

    /**
     * @return array<array-key, mixed>
     */
    private function decodePlaintext(string $data): array
    {
        try {
            $payload = json_decode(
                $data,
                true,
                512,
                JSON_THROW_ON_ERROR,
            );
        } catch (JsonException) {
            throw NotificationCryptographicException::invalidEnvelope();
        }

        if (! is_array($payload)) {
            throw NotificationCryptographicException::invalidEnvelope();
        }

        return $payload;
    }

    /**
     * @param  array<array-key, mixed>  $payload
     */
    private function encodePlaintext(array $payload): string
    {
        try {
            return json_encode(
                $payload,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
            );
        } catch (JsonException) {
            throw NotificationCryptographicException::invalidEnvelope();
        }
    }
}
