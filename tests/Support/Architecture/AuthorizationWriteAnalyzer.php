<?php

namespace Tests\Support\Architecture;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class AuthorizationWriteAnalyzer
{
    public const string RESOURCE_USERS_ROLE_ID = 'users.role_id';

    public const string RESOURCE_ROLES = 'roles';

    public const string RESOURCE_PERMISSIONS = 'permissions';

    public const string RESOURCE_ROLE_PERMISSIONS = 'role_permissions';

    /**
     * @var list<string>
     */
    private const array MODEL_WRITE_METHODS = [
        'create',
        'createquietly',
        'forcecreate',
        'forcecreatequietly',
        'save',
        'savequietly',
        'update',
        'updatequietly',
        'updateorcreate',
        'firstorcreate',
        'firstornew',
        'insert',
        'insertgetid',
        'insertorignore',
        'upsert',
        'delete',
        'deletequietly',
        'forcedelete',
        'forcedeletequietly',
        'destroy',
        'truncate',
        'increment',
        'decrement',
        'incrementeach',
        'decrementeach',
        'fill',
        'forcefill',
        'setattribute',
        'offsetset',
        'push',
        'pushquietly',
        'updateorinsert',
    ];

    /**
     * @var list<string>
     */
    private const array QUERY_WRITE_METHODS = [
        'insert',
        'insertgetid',
        'insertorignore',
        'upsert',
        'update',
        'updateorinsert',
        'delete',
        'truncate',
        'increment',
        'decrement',
        'incrementeach',
        'decrementeach',
    ];

    /**
     * @var list<string>
     */
    private const array PIVOT_WRITE_METHODS = [
        'attach',
        'attachorfail',
        'attachusingcustomclass',
        'detach',
        'detachorfail',
        'detachusingcustomclass',
        'sync',
        'syncorfail',
        'syncdetaching',
        'syncwithoutdetaching',
        'syncwithoutdetachingorfail',
        'syncwithpivotvalues',
        'syncwithpivotvaluesorfail',
        'toggle',
        'toggleorfail',
        'updateexistingpivot',
        'updateexistingpivotorfail',
        'updateexistingpivotusingcustomclass',
        'create',
        'createquietly',
        'createorfirst',
        'createorrestore',
        'createmany',
        'createmanyquietly',
        'save',
        'savequietly',
        'savemany',
        'savemanyquietly',
        'update',
        'updateorcreate',
    ];

    /**
     * @var list<string>
     */
    private const array ROLE_RELATION_WRITE_METHODS = [
        'associate',
        'disassociate',
    ];

    /**
     * @var list<string>
     */
    private const array RAW_SQL_METHODS = [
        'statement',
        'unprepared',
        'affectingstatement',
        'update',
        'insert',
        'delete',
        'select',
        'selectone',
        'cursor',
    ];

    /**
     * @return list<array{file: string, resource: string, operation: string, line: int}>
     */
    public function analyzeDirectory(string $directory): array
    {
        if (! is_dir($directory)) {
            return [];
        }

        $findings = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        );

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $path = $file->getPathname();
            $normalizedPath = str_replace('\\', '/', $path);

            if (str_contains($normalizedPath, '/Database/Migrations/')) {
                continue;
            }

            foreach ($this->analyzeFile($path) as $finding) {
                $findings[] = ['file' => $normalizedPath, ...$finding];
            }
        }

        usort(
            $findings,
            fn (array $a, array $b): int => [$a['file'], $a['line'], $a['resource'], $a['operation']]
                <=> [$b['file'], $b['line'], $b['resource'], $b['operation']],
        );

        return $findings;
    }

    /**
     * @return list<array{resource: string, operation: string, line: int}>
     */
    public function analyzeFile(string $file): array
    {
        $code = file_get_contents($file);

        if ($code === false) {
            return [];
        }

        return $this->analyze($code);
    }

    /**
     * @return list<array{resource: string, operation: string, line: int}>
     */
    public function analyze(string $code): array
    {
        $tokens = $this->tokenize($code);
        $variableTypes = $this->inferVariableTypes($tokens);
        $findings = $this->detectDirectPropertyAssignments($tokens);

        foreach ($this->statementChunks($tokens) as $chunk) {
            $findings = [...$findings, ...$this->analyzeChunk($chunk, $variableTypes)];
        }

        $deduplicated = [];

        foreach ($findings as $finding) {
            $key = $finding['resource'].'|'.$finding['operation'].'|'.$finding['line'];
            $deduplicated[$key] = $finding;
        }

        $results = array_values($deduplicated);

        usort(
            $results,
            fn (array $a, array $b): int => [$a['line'], $a['resource'], $a['operation']]
                <=> [$b['line'], $b['resource'], $b['operation']],
        );

        return $results;
    }

    /**
     * @return list<array{id: int|null, text: string, lower: string, line: int}>
     */
    private function tokenize(string $code): array
    {
        $tokens = [];
        $line = 1;

        foreach (token_get_all($code) as $rawToken) {
            if (is_array($rawToken)) {
                [$id, $text, $line] = $rawToken;

                if (in_array($id, [
                    T_WHITESPACE,
                    T_COMMENT,
                    T_DOC_COMMENT,
                    T_OPEN_TAG,
                    T_CLOSE_TAG,
                ], true)) {
                    $line += substr_count($text, "\n");

                    continue;
                }

                $tokens[] = [
                    'id' => $id,
                    'text' => $text,
                    'lower' => strtolower($text),
                    'line' => $line,
                ];
                $line += substr_count($text, "\n");

                continue;
            }

            if ($rawToken === '') {
                continue;
            }

            $tokens[] = [
                'id' => null,
                'text' => $rawToken,
                'lower' => strtolower($rawToken),
                'line' => $line,
            ];
            $line += substr_count($rawToken, "\n");
        }

        return $tokens;
    }

    /**
     * @param  list<array{id: int|null, text: string, lower: string, line: int}>  $tokens
     * @return list<list<array{id: int|null, text: string, lower: string, line: int}>>
     */
    private function statementChunks(array $tokens): array
    {
        $chunks = [];
        $current = [];

        foreach ($tokens as $token) {
            $current[] = $token;

            if ($token['text'] === ';') {
                $chunks[] = $current;
                $current = [];
            }
        }

        if ($current !== []) {
            $chunks[] = $current;
        }

        return $chunks;
    }

    /**
     * @param  list<array{id: int|null, text: string, lower: string, line: int}>  $tokens
     * @return array<string, string>
     */
    private function inferVariableTypes(array $tokens): array
    {
        $types = [];
        $count = count($tokens);

        for ($index = 0; $index < $count - 1; $index++) {
            if (! $this->isNameToken($tokens[$index])) {
                continue;
            }

            $type = $this->modelType($tokens[$index]['text']);
            $next = $tokens[$index + 1];

            if ($type !== null && $next['id'] === T_VARIABLE) {
                $types[$next['text']] = $type;
            }
        }

        foreach ($this->statementChunks($tokens) as $chunk) {
            $chunkCount = count($chunk);

            for ($index = 0; $index < $chunkCount - 1; $index++) {
                if (
                    $chunk[$index]['id'] !== T_VARIABLE
                    || $chunk[$index + 1]['text'] !== '='
                ) {
                    continue;
                }

                $type = $this->typeFromExpression($chunk, $index + 2, $types);

                if ($type !== null) {
                    $types[$chunk[$index]['text']] = $type;
                }
            }

            for ($index = 0; $index < $chunkCount - 1; $index++) {
                if ($chunk[$index]['id'] !== T_FOREACH) {
                    continue;
                }

                $asIndex = null;

                for ($cursor = $index + 1; $cursor < $chunkCount - 1; $cursor++) {
                    if ($chunk[$cursor]['id'] === T_AS) {
                        $asIndex = $cursor;

                        break;
                    }
                }

                if (
                    $asIndex === null
                    || ! isset($chunk[$asIndex + 1])
                    || $chunk[$asIndex + 1]['id'] !== T_VARIABLE
                ) {
                    continue;
                }

                $type = $this->detectTypeInRange($chunk, $index + 1, $asIndex, $types);

                if ($type !== null) {
                    $types[$chunk[$asIndex + 1]['text']] = $type;
                }
            }
        }

        return $types;
    }

    /**
     * @param  list<array{id: int|null, text: string, lower: string, line: int}>  $chunk
     * @param  array<string, string>  $knownTypes
     */
    private function typeFromExpression(array $chunk, int $start, array $knownTypes): ?string
    {
        if (! isset($chunk[$start])) {
            return null;
        }

        $token = $chunk[$start];

        if ($token['id'] === T_NEW && isset($chunk[$start + 1])) {
            return $this->modelType($chunk[$start + 1]['text']);
        }

        if ($token['id'] === T_VARIABLE) {
            $knownType = $knownTypes[$token['text']] ?? null;
            $nextToken = $chunk[$start + 1] ?? null;

            if (
                $knownType !== null
                && ($nextToken === null || in_array($nextToken['text'], [';', ',', ')', ']'], true))
            ) {
                return $knownType;
            }

            return null;
        }

        if (! $this->isNameToken($token)) {
            return null;
        }

        $basename = strtolower($this->identifierBasename($token['text']));
        $nextToken = $chunk[$start + 1] ?? null;
        $afterNext = $chunk[$start + 2] ?? null;

        if ($basename === 'db' && $nextToken !== null && $nextToken['text'] === '::') {
            if ($afterNext !== null && strtolower($afterNext['text']) === 'connection') {
                return 'DbConnection';
            }

            if (
                $afterNext !== null
                && strtolower($afterNext['text']) === 'table'
                && isset($chunk[$start + 3], $chunk[$start + 4])
                && $chunk[$start + 3]['text'] === '('
                && $chunk[$start + 4]['id'] === T_CONSTANT_ENCAPSED_STRING
            ) {
                return 'QueryTable:'.$this->normalizeTableName($chunk[$start + 4]['text']);
            }
        }

        if ($basename === 'auth') {
            $slice = array_slice($chunk, $start);

            if ($this->tokensReferenceAuthenticatedUser($slice)) {
                return 'User';
            }
        }

        $type = $this->modelType($token['text']);

        if ($type !== null && $nextToken !== null && $nextToken['text'] === '::') {
            return $type;
        }

        return null;
    }

    /**
     * @param  list<array{id: int|null, text: string, lower: string, line: int}>  $tokens
     * @param  array<string, string>  $knownTypes
     */
    private function detectTypeInRange(array $tokens, int $start, int $end, array $knownTypes): ?string
    {
        for ($index = $start; $index < $end; $index++) {
            $token = $tokens[$index];

            if ($token['id'] === T_NEW && isset($tokens[$index + 1])) {
                $type = $this->modelType($tokens[$index + 1]['text']);

                if ($type !== null) {
                    return $type;
                }
            }

            if ($token['id'] === T_VARIABLE && isset($knownTypes[$token['text']])) {
                return $knownTypes[$token['text']];
            }

            if (! $this->isNameToken($token)) {
                continue;
            }

            $basename = strtolower($this->identifierBasename($token['text']));

            if ($basename === 'auth') {
                $slice = array_slice($tokens, $index, $end - $index);

                if ($this->tokensReferenceAuthenticatedUser($slice)) {
                    return 'User';
                }
            }

            $type = $this->modelType($token['text']);

            if (
                $type !== null
                && isset($tokens[$index + 1])
                && $tokens[$index + 1]['text'] === '::'
            ) {
                return $type;
            }
        }

        return null;
    }

    /**
     * @param  list<array{id: int|null, text: string, lower: string, line: int}>  $tokens
     */
    private function tokensReferenceAuthenticatedUser(array $tokens): bool
    {
        $hasAuthSource = false;
        $hasUserCall = false;
        $count = count($tokens);

        for ($index = 0; $index < $count; $index++) {
            $token = $tokens[$index];
            $next = $tokens[$index + 1] ?? null;

            if (
                $this->isNameToken($token)
                && strtolower($this->identifierBasename($token['text'])) === 'auth'
                && $next !== null
                && in_array($next['text'], ['::', '('], true)
            ) {
                $hasAuthSource = true;
            }

            if (
                in_array($token['text'], ['->', '?->', '::'], true)
                && isset($tokens[$index + 1], $tokens[$index + 2])
                && $this->isIdentifier($tokens[$index + 1]['text'])
                && strtolower($tokens[$index + 1]['text']) === 'user'
                && $tokens[$index + 2]['text'] === '('
            ) {
                $hasUserCall = true;
            }
        }

        return $hasAuthSource && $hasUserCall;
    }

    private function modelType(string $identifier): ?string
    {
        $basename = $this->identifierBasename($identifier);

        return match (strtolower($basename)) {
            'role' => 'Role',
            'permission' => 'Permission',
            'user' => 'User',
            default => null,
        };
    }

    private function identifierBasename(string $identifier): string
    {
        $identifier = ltrim($identifier, '\\');
        $parts = explode('\\', $identifier);

        return (string) end($parts);
    }

    /**
     * @param  array{id: int|null, text: string, lower: string, line: int}  $token
     */
    private function isNameToken(array $token): bool
    {
        return in_array($token['id'], [
            T_STRING,
            T_NAME_QUALIFIED,
            T_NAME_FULLY_QUALIFIED,
            T_NAME_RELATIVE,
        ], true) || $this->isIdentifier($token['text']);
    }

    private function isIdentifier(string $text): bool
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $text) === 1;
    }

    /**
     * @param  list<array{id: int|null, text: string, lower: string, line: int}>  $chunk
     * @param  array<string, string>  $variableTypes
     * @return list<array{resource: string, operation: string, line: int}>
     */
    private function analyzeChunk(array $chunk, array $variableTypes): array
    {
        $findings = [];
        $count = count($chunk);
        $staticRoots = [];
        $calls = [];
        $types = [];
        $tables = [];
        $containsRoleId = false;

        for ($index = 0; $index < $count; $index++) {
            $token = $chunk[$index];

            if ($token['id'] === T_VARIABLE && isset($variableTypes[$token['text']])) {
                $mappedType = $variableTypes[$token['text']];

                if (str_starts_with($mappedType, 'QueryTable:')) {
                    $tables[] = substr($mappedType, strlen('QueryTable:'));
                    $types['QueryBuilder'] = true;
                } else {
                    $types[$mappedType] = true;
                }
            }

            if ($this->tokenTextEquals($token, 'role_id')) {
                $containsRoleId = true;
            }

            if ($token['id'] === T_NEW && isset($chunk[$index + 1])) {
                $type = $this->modelType($chunk[$index + 1]['text']);

                if ($type !== null) {
                    $types[$type] = true;
                }
            }

            if (
                $token['text'] === '::'
                && isset($chunk[$index - 1])
                && $this->isNameToken($chunk[$index - 1])
            ) {
                $basename = strtolower($this->identifierBasename($chunk[$index - 1]['text']));

                if (in_array($basename, ['role', 'permission', 'user', 'auth', 'db'], true)) {
                    $staticRoots[$basename] = true;
                }

                if (in_array($basename, ['role', 'permission', 'user'], true)) {
                    $types[ucfirst($basename)] = true;
                }
            }

            if (
                in_array($token['text'], ['->', '?->', '::'], true)
                && isset($chunk[$index + 1], $chunk[$index + 2])
                && $this->isIdentifier($chunk[$index + 1]['text'])
                && $chunk[$index + 2]['text'] === '('
            ) {
                $calls[] = [
                    'name' => strtolower($chunk[$index + 1]['text']),
                    'static' => $token['text'] === '::',
                    'line' => $chunk[$index + 1]['line'],
                    'index' => $index + 1,
                ];
            }
        }

        if ($this->tokensReferenceAuthenticatedUser($chunk)) {
            $types['User'] = true;
        }

        foreach ($calls as $call) {
            if ($call['name'] !== 'table') {
                continue;
            }

            $table = $this->stringLiteralAfterCall($chunk, $call['index']);

            if ($table !== null) {
                $tables[] = $table;
            }
        }

        $tables = array_values(array_unique($tables));
        $relationStartIndex = $this->relationStartIndex($calls, $types);
        $writeCalls = array_values(array_filter(
            $calls,
            fn (array $call): bool => in_array($call['name'], self::MODEL_WRITE_METHODS, true)
                && ($relationStartIndex === null || $call['index'] < $relationStartIndex),
        ));

        if (isset($types['Role']) && $writeCalls !== []) {
            foreach ($writeCalls as $call) {
                $findings[] = [
                    'resource' => self::RESOURCE_ROLES,
                    'operation' => $call['name'],
                    'line' => $call['line'],
                ];
            }
        }

        if (isset($types['Permission']) && $writeCalls !== []) {
            foreach ($writeCalls as $call) {
                $findings[] = [
                    'resource' => self::RESOURCE_PERMISSIONS,
                    'operation' => $call['name'],
                    'line' => $call['line'],
                ];
            }
        }

        if (isset($types['User']) && $containsRoleId) {
            foreach ($writeCalls as $call) {
                $findings[] = [
                    'resource' => self::RESOURCE_USERS_ROLE_ID,
                    'operation' => $call['name'],
                    'line' => $call['line'],
                ];
            }
        }

        $findings = [...$findings, ...$this->analyzeRelations($calls, $types)];

        foreach ($tables as $table) {
            $queryWriteCalls = array_values(array_filter(
                $calls,
                fn (array $call): bool => in_array($call['name'], self::QUERY_WRITE_METHODS, true),
            ));

            if ($queryWriteCalls === []) {
                continue;
            }

            if ($table === 'users') {
                if (! $containsRoleId) {
                    continue;
                }

                foreach ($queryWriteCalls as $call) {
                    $findings[] = [
                        'resource' => self::RESOURCE_USERS_ROLE_ID,
                        'operation' => 'query-builder-'.$call['name'],
                        'line' => $call['line'],
                    ];
                }

                continue;
            }

            if (in_array($table, ['roles', 'permissions', 'role_permissions'], true)) {
                foreach ($queryWriteCalls as $call) {
                    $findings[] = [
                        'resource' => $table,
                        'operation' => 'query-builder-'.$call['name'],
                        'line' => $call['line'],
                    ];
                }
            }
        }

        $isDatabaseContext = isset($staticRoots['db']) || isset($types['DbConnection']);

        if ($isDatabaseContext) {
            $findings = [...$findings, ...$this->analyzeRawDatabaseCalls($chunk, $calls, $isDatabaseContext)];
        }

        return $findings;
    }

    /**
     * @param  list<array{name: string, static: bool, line: int, index: int}>  $calls
     * @param  array<string, bool>  $types
     */
    private function relationStartIndex(array $calls, array $types): ?int
    {
        $indexes = [];

        foreach ($calls as $call) {
            if (
                in_array($call['name'], ['permissions', 'roles'], true)
                && (isset($types['Role']) || isset($types['Permission']))
            ) {
                $indexes[] = $call['index'];
            }

            if ($call['name'] === 'role' && isset($types['User'])) {
                $indexes[] = $call['index'];
            }

            if ($call['name'] === 'users' && isset($types['Role'])) {
                $indexes[] = $call['index'];
            }
        }

        return $indexes === [] ? null : min($indexes);
    }

    /**
     * @param  list<array{name: string, static: bool, line: int, index: int}>  $calls
     * @param  array<string, bool>  $types
     * @return list<array{resource: string, operation: string, line: int}>
     */
    private function analyzeRelations(array $calls, array $types): array
    {
        $findings = [];

        foreach ($calls as $relationCall) {
            if (in_array($relationCall['name'], ['permissions', 'roles'], true)) {
                if (! isset($types['Role']) && ! isset($types['Permission'])) {
                    continue;
                }

                foreach ($calls as $call) {
                    if (
                        $call['index'] > $relationCall['index']
                        && in_array($call['name'], self::PIVOT_WRITE_METHODS, true)
                    ) {
                        $findings[] = [
                            'resource' => self::RESOURCE_ROLE_PERMISSIONS,
                            'operation' => 'relation-'.$call['name'],
                            'line' => $call['line'],
                        ];
                    }
                }

                continue;
            }

            if ($relationCall['name'] === 'role' && isset($types['User'])) {
                foreach ($calls as $call) {
                    if (
                        $call['index'] > $relationCall['index']
                        && in_array($call['name'], self::ROLE_RELATION_WRITE_METHODS, true)
                    ) {
                        $findings[] = [
                            'resource' => self::RESOURCE_USERS_ROLE_ID,
                            'operation' => 'relation-role-'.$call['name'],
                            'line' => $call['line'],
                        ];
                    }
                }

                continue;
            }

            if ($relationCall['name'] === 'users' && isset($types['Role'])) {
                foreach ($calls as $call) {
                    if (
                        $call['index'] > $relationCall['index']
                        && $this->isRelationWriteMethod($call['name'])
                    ) {
                        $findings[] = [
                            'resource' => self::RESOURCE_USERS_ROLE_ID,
                            'operation' => 'relation-users-'.$call['name'],
                            'line' => $call['line'],
                        ];
                    }
                }
            }
        }

        return $findings;
    }

    private function isRelationWriteMethod(string $method): bool
    {
        return in_array($method, self::MODEL_WRITE_METHODS, true)
            || in_array($method, self::PIVOT_WRITE_METHODS, true)
            || in_array($method, ['createorfirst', 'createorrestore'], true);
    }

    /**
     * @param  list<array{id: int|null, text: string, lower: string, line: int}>  $chunk
     * @param  list<array{name: string, static: bool, line: int, index: int}>  $calls
     * @return list<array{resource: string, operation: string, line: int}>
     */
    private function analyzeRawDatabaseCalls(array $chunk, array $calls, bool $isDatabaseContext): array
    {
        $rawCalls = array_values(array_filter(
            $calls,
            fn (array $call): bool => in_array($call['name'], self::RAW_SQL_METHODS, true)
                && ($call['static'] || $isDatabaseContext),
        ));

        if ($rawCalls === []) {
            return [];
        }

        $sql = '';

        foreach ($chunk as $token) {
            if (in_array($token['id'], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
                $sql .= ' '.$this->unquote($token['text']);
            }
        }

        $sql = strtolower($sql);
        $findings = [];

        foreach ($rawCalls as $call) {
            if (preg_match('/\b(update|insert|replace|delete|truncate)\b/', $sql) !== 1) {
                continue;
            }

            if (preg_match('/\brole_id\b/', $sql) === 1 && preg_match('/\busers\b/', $sql) === 1) {
                $findings[] = [
                    'resource' => self::RESOURCE_USERS_ROLE_ID,
                    'operation' => 'raw-sql-'.$call['name'],
                    'line' => $call['line'],
                ];
            }

            foreach (['roles', 'permissions', 'role_permissions'] as $table) {
                if (preg_match('/\b'.$table.'\b/', $sql) === 1) {
                    $findings[] = [
                        'resource' => $table,
                        'operation' => 'raw-sql-'.$call['name'],
                        'line' => $call['line'],
                    ];
                }
            }
        }

        return $findings;
    }

    /**
     * @param  list<array{id: int|null, text: string, lower: string, line: int}>  $tokens
     * @return list<array{resource: string, operation: string, line: int}>
     */
    private function detectDirectPropertyAssignments(array $tokens): array
    {
        $findings = [];
        $assignmentOperators = [
            '=',
            '+=',
            '-=',
            '*=',
            '/=',
            '.=',
            '%=',
            '&=',
            '|=',
            '^=',
            '<<=',
            '>>=',
            '??=',
            '**=',
            '++',
            '--',
        ];

        foreach ($tokens as $index => $token) {
            if (! $this->tokenTextEquals($token, 'role_id')) {
                continue;
            }

            $previous = $tokens[$index - 1] ?? null;
            $next = $tokens[$index + 1] ?? null;

            if (
                $previous !== null
                && in_array($previous['text'], ['->', '?->'], true)
                && $next !== null
                && in_array($next['text'], $assignmentOperators, true)
            ) {
                $findings[] = [
                    'resource' => self::RESOURCE_USERS_ROLE_ID,
                    'operation' => 'direct-property-assignment',
                    'line' => $token['line'],
                ];

                continue;
            }

            $assignment = $tokens[$index + 2] ?? null;

            if (
                $previous !== null
                && $previous['text'] === '['
                && $next !== null
                && $next['text'] === ']'
                && $assignment !== null
                && in_array($assignment['text'], $assignmentOperators, true)
            ) {
                $findings[] = [
                    'resource' => self::RESOURCE_USERS_ROLE_ID,
                    'operation' => 'array-property-assignment',
                    'line' => $token['line'],
                ];
            }
        }

        return $findings;
    }

    /**
     * @param  list<array{id: int|null, text: string, lower: string, line: int}>  $chunk
     */
    private function stringLiteralAfterCall(array $chunk, int $callIndex): ?string
    {
        $cursor = $callIndex + 1;

        if (! isset($chunk[$cursor]) || $chunk[$cursor]['text'] !== '(') {
            return null;
        }

        $cursor++;

        if (
            ! isset($chunk[$cursor])
            || $chunk[$cursor]['id'] !== T_CONSTANT_ENCAPSED_STRING
        ) {
            return null;
        }

        return $this->normalizeTableName($chunk[$cursor]['text']);
    }

    private function normalizeTableName(string $value): string
    {
        $value = strtolower($this->unquote($value));
        $value = preg_replace('/\s+as\s+.*$/', '', $value) ?? $value;
        $value = preg_split('/\s+/', trim($value))[0] ?? $value;
        $value = $this->unquote($value);
        $parts = explode('.', $value);

        return $this->unquote((string) end($parts));
    }

    private function unquote(string $value): string
    {
        return trim($value, "'\"`");
    }

    /**
     * @param  array{id: int|null, text: string, lower: string, line: int}  $token
     */
    private function tokenTextEquals(array $token, string $expected): bool
    {
        return strtolower($this->unquote($token['text'])) === strtolower($expected);
    }
}
