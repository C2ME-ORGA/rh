<?php

namespace Tests\Unit\Shared\Storage;

use App\Shared\Storage\Enums\ChecksumAlgorithm;
use App\Shared\Storage\Enums\DocumentStatus;
use App\Shared\Storage\Enums\FileSecurityStatus;
use App\Shared\Storage\Enums\IntegrityStatus;
use PHPUnit\Framework\TestCase;

class StorageEnumsTest extends TestCase
{
    public function test_document_statuses_distinguish_active_and_logically_deleted_documents(): void
    {
        $this->assertSame(
            ['active', 'logically_deleted'],
            array_map(
                static fn (DocumentStatus $status): string => $status->value,
                DocumentStatus::cases(),
            ),
        );
    }

    public function test_file_security_statuses_expose_only_neutral_contract_states(): void
    {
        $this->assertSame(
            ['not_scanned', 'pending', 'clean', 'rejected', 'error'],
            array_map(
                static fn (FileSecurityStatus $status): string => $status->value,
                FileSecurityStatus::cases(),
            ),
        );
    }

    public function test_integrity_statuses_match_contract_states(): void
    {
        $this->assertSame(
            ['valid', 'mismatch'],
            array_map(
                static fn (IntegrityStatus $status): string => $status->value,
                IntegrityStatus::cases(),
            ),
        );
    }

    public function test_checksum_algorithms_expose_sha256_and_expected_hex_length(): void
    {
        $this->assertSame(
            ['sha256'],
            array_map(
                static fn (ChecksumAlgorithm $algorithm): string => $algorithm->value,
                ChecksumAlgorithm::cases(),
            ),
        );
        $this->assertSame(64, ChecksumAlgorithm::Sha256->hexLength());
    }
}
