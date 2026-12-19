<?php

namespace Tests\Support\Architecture;

use Symfony\Component\Finder\Finder;

final class PhpReferenceExtractor
{
    /**
     * Extract referenced PHP names (imports and inline qualified names) matching a namespace prefix.
     * Namespace declarations are ignored.
     *
     * @return list<string>
     */
    public function referencesInFile(string $file, string $namespacePrefix): array
    {
        $code = file_get_contents($file);

        if ($code === false) {
            return [];
        }

        $prefix = trim($namespacePrefix, '\\').'\\';
        $tokens = token_get_all($code);
        $references = [];
        $skipNamespaceDeclaration = false;

        foreach ($tokens as $token) {
            if (! is_array($token)) {
                if ($token === ';' || $token === '{') {
                    $skipNamespaceDeclaration = false;
                }

                continue;
            }

            [$id, $text] = $token;

            if ($id === T_NAMESPACE) {
                $skipNamespaceDeclaration = true;

                continue;
            }

            if (
                $id === T_NAME_QUALIFIED ||
                $id === T_NAME_FULLY_QUALIFIED ||
                $id === T_NAME_RELATIVE
            ) {
                if ($skipNamespaceDeclaration) {
                    $skipNamespaceDeclaration = false;

                    continue;
                }

                $name = ltrim($text, '\\');

                if (str_starts_with($name, $prefix)) {
                    $references[$name] = true;
                }

                continue;
            }

            if ($skipNamespaceDeclaration && $id === T_STRING) {
                $skipNamespaceDeclaration = false;
            }
        }

        $references = array_keys($references);
        sort($references, SORT_STRING);

        return $references;
    }

    /**
     * @return list<array{file: string, reference: string}>
     */
    public function referencesInDirectory(string $directory, string $namespacePrefix): array
    {
        if (! is_dir($directory)) {
            return [];
        }

        $results = [];

        $finder = Finder::create()
            ->files()
            ->in($directory)
            ->name('*.php')
            ->sortByName();

        foreach ($finder as $file) {
            $path = $file->getRealPath() ?: $file->getPathname();

            foreach ($this->referencesInFile($path, $namespacePrefix) as $reference) {
                $results[] = [
                    'file' => $path,
                    'reference' => $reference,
                ];
            }
        }

        return $results;
    }
}
