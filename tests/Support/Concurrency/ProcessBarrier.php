<?php

namespace Tests\Support\Concurrency;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

final readonly class ProcessBarrier
{
    public function __construct(
        private string $directory,
    ) {}

    /**
     * @param  array<string, int|string|null>  $metadata
     */
    public function arriveAndWait(
        string $gate,
        string $participant,
        array $metadata,
        int $timeoutSeconds,
    ): void {
        $this->assertToken($gate);
        $this->assertToken($participant);

        if ($timeoutSeconds < 1 || $timeoutSeconds > 600) {
            throw new InvalidArgumentException('Timeout de barrière invalide.');
        }

        $this->mutateState($gate, function (array $state) use ($participant, $metadata): array {
            if (isset($state['participants'][$participant])) {
                throw new RuntimeException('Un worker est déjà arrivé à cette barrière.');
            }

            $state['participants'][$participant] = $metadata;

            return $state;
        });

        $startedAt = hrtime(true);
        $deadline = $startedAt + ($timeoutSeconds * 1_000_000_000);

        while (hrtime(true) < $deadline) {
            if ($this->readState($gate)['released']) {
                return;
            }

            usleep(5_000);
        }

        throw new RuntimeException('Timeout de barrière atteint.');
    }

    /**
     * @param  list<string>  $participants
     * @return array<string, array<string, int|string|null>>
     */
    public function waitForParticipants(
        string $gate,
        array $participants,
        int $timeoutSeconds,
        ?callable $monitor = null,
    ): array {
        $this->assertToken($gate);

        if ($participants === [] || $timeoutSeconds < 1 || $timeoutSeconds > 600) {
            throw new InvalidArgumentException('Participants ou timeout de barrière invalide.');
        }

        foreach ($participants as $participant) {
            $this->assertToken($participant);
        }

        $startedAt = hrtime(true);
        $deadline = $startedAt + ($timeoutSeconds * 1_000_000_000);
        $expected = array_fill_keys($participants, true);

        while (hrtime(true) < $deadline) {
            $state = $this->readState($gate);
            $arrived = array_keys($state['participants']);
            $unexpected = array_diff($arrived, array_keys($expected));

            if ($unexpected !== []) {
                throw new RuntimeException('Participant inattendu à une barrière de concurrence.');
            }

            if (count(array_intersect($arrived, array_keys($expected))) === count($expected)) {
                return array_intersect_key($state['participants'], $expected);
            }

            if ($monitor !== null) {
                $monitor($arrived);
            }

            usleep(5_000);
        }

        throw new RuntimeException('Timeout d’arrivée à une barrière de concurrence.');
    }

    public function release(string $gate): void
    {
        $this->assertToken($gate);

        $this->mutateState($gate, static function (array $state): array {
            $state['released'] = true;

            return $state;
        });
    }

    /**
     * @return array{participants: array<string, array<string, int|string|null>>, released: bool}
     */
    private function readState(string $gate): array
    {
        return $this->withLock($gate, LOCK_SH, static function ($handle): array {
            rewind($handle);
            $contents = stream_get_contents($handle);

            if (! is_string($contents) || trim($contents) === '') {
                return ['participants' => [], 'released' => false];
            }

            try {
                $state = json_decode($contents, true, 16, JSON_THROW_ON_ERROR);
            } catch (Throwable $exception) {
                throw new RuntimeException('État de barrière illisible.', 0, $exception);
            }

            if (
                ! is_array($state)
                || ! is_array($state['participants'] ?? null)
                || ! is_bool($state['released'] ?? null)
            ) {
                throw new RuntimeException('État de barrière invalide.');
            }

            return [
                'participants' => $state['participants'],
                'released' => $state['released'],
            ];
        });
    }

    private function mutateState(string $gate, callable $mutation): void
    {
        $this->withLock($gate, LOCK_EX, static function ($handle) use ($mutation): void {
            rewind($handle);
            $contents = stream_get_contents($handle);
            $state = ['participants' => [], 'released' => false];

            if (is_string($contents) && trim($contents) !== '') {
                try {
                    $decoded = json_decode($contents, true, 16, JSON_THROW_ON_ERROR);
                } catch (Throwable $exception) {
                    throw new RuntimeException('État de barrière illisible.', 0, $exception);
                }

                if (
                    ! is_array($decoded)
                    || ! is_array($decoded['participants'] ?? null)
                    || ! is_bool($decoded['released'] ?? null)
                ) {
                    throw new RuntimeException('État de barrière invalide.');
                }

                $state = [
                    'participants' => $decoded['participants'],
                    'released' => $decoded['released'],
                ];
            }

            $state = $mutation($state);
            $encoded = json_encode(
                $state,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            );

            if (! ftruncate($handle, 0) || rewind($handle) === false) {
                throw new RuntimeException('Impossible de mettre à jour une barrière.');
            }

            if (fwrite($handle, $encoded) !== strlen($encoded) || ! fflush($handle)) {
                throw new RuntimeException('Écriture incomplète de l’état de barrière.');
            }
        });
    }

    private function withLock(string $gate, int $lock, callable $callback): mixed
    {
        $path = $this->directory.DIRECTORY_SEPARATOR.'gate-'.$gate.'.lock';
        $handle = @fopen($path, 'c+b');

        if (! is_resource($handle)) {
            throw new RuntimeException('Impossible d’ouvrir le verrou de barrière.');
        }

        try {
            @chmod($path, 0600);

            if (! flock($handle, $lock)) {
                throw new RuntimeException('Impossible de prendre le verrou de barrière.');
            }

            try {
                return $callback($handle);
            } finally {
                flock($handle, LOCK_UN);
            }
        } finally {
            fclose($handle);
        }
    }

    private function assertToken(string $value): void
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,80}$/D', $value) !== 1) {
            throw new InvalidArgumentException('Identifiant de barrière invalide.');
        }
    }
}
