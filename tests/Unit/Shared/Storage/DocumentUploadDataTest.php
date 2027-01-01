<?php

namespace Tests\Unit\Shared\Storage;

use App\Shared\Storage\Data\DocumentIdentifierData;
use App\Shared\Storage\Data\DocumentUploadData;
use App\Shared\Storage\Data\ReplaceDocumentData;
use App\Shared\Storage\Exceptions\InvalidStorageRequestException;
use Error;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DocumentUploadDataTest extends TestCase
{
    private const string DOCUMENT_ID = '550e8400-e29b-41d4-a716-446655440000';

    public function test_valid_upload_exposes_controlled_properties_and_accepts_binary_content(): void
    {
        $upload = new DocumentUploadData(
            fileName: 'contrat.pdf',
            mimeType: 'application/pdf',
            contents: "%PDF-1.4\x00\xFF",
        );

        $this->assertSame('contrat.pdf', $upload->fileName);
        $this->assertSame('application/pdf', $upload->mimeType);
        $this->assertSame("%PDF-1.4\x00\xFF", $upload->contents);
    }

    public function test_upload_is_immutable(): void
    {
        $upload = new DocumentUploadData('contrat.pdf', 'application/pdf', 'contenu');

        $this->expectException(Error::class);

        $upload->fileName = 'autre.pdf';
    }

    /**
     * @return array<string, array{string}>
     */
    public static function validFileNames(): array
    {
        return [
            'simple' => ['contrat.pdf'],
            'espaces' => ['Attestation employeur 2026.pdf'],
            'accents' => ['évaluation_finale.docx'],
            'maximale' => [str_repeat('a', 251).'.pdf'],
        ];
    }

    #[DataProvider('validFileNames')]
    public function test_valid_file_names_are_accepted(string $fileName): void
    {
        $upload = new DocumentUploadData($fileName, 'application/pdf', 'contenu');

        $this->assertSame($fileName, $upload->fileName);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidFileNames(): array
    {
        return [
            'vide' => [''],
            'espaces seulement' => ['   '],
            'espace initial' => [' contrat.pdf'],
            'espace final' => ['contrat.pdf '],
            'point' => ['.'],
            'double point' => ['..'],
            'separateur slash' => ['dossier/contrat.pdf'],
            'separateur antislash' => ['dossier\\contrat.pdf'],
            'retour ligne' => ["contrat\n.pdf"],
            'caractere nul' => ["contrat\x00.pdf"],
            'caractere controle' => ["contrat\x1F.pdf"],
            'trop long' => [str_repeat('a', 256)],
            'utf8 invalide' => ["\xC3\x28.pdf"],
        ];
    }

    #[DataProvider('invalidFileNames')]
    public function test_invalid_file_names_are_rejected(string $fileName): void
    {
        $this->expectException(InvalidStorageRequestException::class);

        new DocumentUploadData($fileName, 'application/pdf', 'contenu');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function validMimeTypes(): array
    {
        return [
            'pdf' => ['application/pdf'],
            'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
            'texte' => ['text/plain'],
            'svg' => ['image/svg+xml'],
        ];
    }

    #[DataProvider('validMimeTypes')]
    public function test_valid_mime_types_are_accepted(string $mimeType): void
    {
        $upload = new DocumentUploadData('contrat.pdf', $mimeType, 'contenu');

        $this->assertSame($mimeType, $upload->mimeType);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidMimeTypes(): array
    {
        return [
            'vide' => [''],
            'majuscules' => ['APPLICATION/PDF'],
            'sans sous-type' => ['application'],
            'avec parametre' => ['application/pdf; charset=utf-8'],
            'espace initial' => [' application/pdf'],
            'espace final' => ['application/pdf '],
            'retour ligne' => ["application/pdf\n"],
            'non ascii' => ['application/pdfé'],
            'trop long' => ['a/'.str_repeat('b', 126)],
        ];
    }

    #[DataProvider('invalidMimeTypes')]
    public function test_invalid_mime_types_are_rejected(string $mimeType): void
    {
        $this->expectException(InvalidStorageRequestException::class);

        new DocumentUploadData('contrat.pdf', $mimeType, 'contenu');
    }

    public function test_binary_contents_are_preserved_without_text_processing(): void
    {
        $binary = "\x00\xFF\xFE\x80\n\r\t\x01";

        $upload = new DocumentUploadData('archive.bin', 'application/octet-stream', $binary);

        $this->assertSame($binary, $upload->contents);
        $this->assertSame(strlen($binary), strlen($upload->contents));
    }

    public function test_empty_contents_are_rejected(): void
    {
        $this->expectException(InvalidStorageRequestException::class);

        new DocumentUploadData('contrat.pdf', 'application/pdf', '');
    }

    public function test_replace_request_groups_identifier_and_new_version(): void
    {
        $document = new DocumentIdentifierData(self::DOCUMENT_ID);
        $upload = new DocumentUploadData('avenant.pdf', 'application/pdf', 'nouveau contenu');
        $replace = new ReplaceDocumentData($document, $upload);

        $this->assertSame($document, $replace->document);
        $this->assertSame($upload, $replace->newVersion);
    }

    public function test_replace_request_rejects_invalid_identifier(): void
    {
        $this->expectException(InvalidStorageRequestException::class);

        new ReplaceDocumentData(
            new DocumentIdentifierData('identifiant-invalide'),
            new DocumentUploadData('avenant.pdf', 'application/pdf', 'nouveau contenu'),
        );
    }
}
