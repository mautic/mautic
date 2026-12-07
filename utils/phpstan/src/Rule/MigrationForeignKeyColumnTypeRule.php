<?php

declare(strict_types=1);

namespace Utils\PHPStan\Rule;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeFinder;
use PhpParser\PrettyPrinter\Standard;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassMethodNode;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * A foreign key column in a migration must take its type from the referenced column, not hard-code it.
 *
 * Old installations can still have a signed INT primary key, fresh ones have INT UNSIGNED. MySQL only adds a foreign
 * key when both columns have the same type, so a hard-coded type works in CI but stops the upgrade on a legacy
 * installation:
 *
 *     `form_id` INT UNSIGNED NOT NULL,
 *     ...
 *     FOREIGN KEY (`form_id`) REFERENCES `{$forms}` (`id`)
 *
 * Read the type of the referenced column instead:
 *
 *     $formIdType = $this->getColumnTypeSignedOrUnsigned($schema, 'forms', 'id');
 *     `form_id` INT {$formIdType} NOT NULL,
 *
 * Both raw SQL in addSql() and the Doctrine Schema API are checked in up(). A foreign key to a table created in the
 * same up() is skipped, because both columns are new. Table names are compared as written, so a reference that can't
 * be matched to a created table is reported. Ignore it with a reason when the referenced column is known to be
 * unsigned on every supported installation.
 *
 * @implements Rule<InClassMethodNode>
 */
final class MigrationForeignKeyColumnTypeRule implements Rule
{
    /**
     * @var string
     */
    private const MIGRATION_CLASS = 'Mautic\CoreBundle\Doctrine\AbstractMauticMigration';

    /**
     * @var string
     */
    private const ERROR_MESSAGE = 'Foreign key column "%s" references "%s" but its type is hard-coded as "%s". Legacy installations can have a signed "%s.%s", which makes the foreign key fail. Use $this->getColumnTypeSignedOrUnsigned($schema, \'%s\', \'%s\') to match the referenced column.';

    /**
     * Matches the column and the referenced table and column of a foreign key in SQL.
     *
     * @var string
     */
    private const SQL_FOREIGN_KEY_PATTERN = '/FOREIGN\s+KEY\s*\(\s*`?(\w+)`?\s*\)\s*REFERENCES\s+([^\s(]+)\s*\(\s*`?(\w+)`?/i';

    /**
     * @var string
     */
    private const SQL_CREATE_TABLE_PATTERN = '/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?([^\s(]+)/i';

    /**
     * Matches a column definition with a literal integer type. A placeholder right after the type, e.g. INT {$type},
     * means the signedness comes from code, so it does not match.
     *
     * @var string
     */
    private const SQL_COLUMN_DEFINITION_PATTERN = '/(?<![\w.])`?%s`?\s+((?:BIG)?INT(?:EGER)?)\b(?:\s*\(\d+\))?+(?!\s*\{\{)(\s+UNSIGNED)?/i';

    /**
     * @var string[]
     */
    private const SCHEMA_INTEGER_TYPES = ['integer', 'bigint'];

    private NodeFinder $nodeFinder;

    private Standard $printer;

    /**
     * Expressions found in the SQL of the current method, referenced from the SQL templates as {{index}}.
     *
     * @var list<Expr>
     */
    private array $expressions = [];

    private Scope $scope;

    private ClassReflection $classReflection;

    /**
     * @var Node\Stmt[]
     */
    private array $stmts = [];

    /**
     * Variables being resolved in describeTable(), to stop on a variable that is assigned from itself.
     *
     * @var array<string, true>
     */
    private array $resolvingVariables = [];

    public function __construct()
    {
        $this->nodeFinder = new NodeFinder();
        $this->printer    = new Standard();
    }

    public function getNodeType(): string
    {
        return InClassMethodNode::class;
    }

    /**
     * @param InClassMethodNode $node
     *
     * @return list<\PHPStan\Rules\IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        $method = $node->getOriginalNode();

        if ('up' !== $method->name->toLowerString() || null === $method->stmts) {
            return [];
        }

        if (!$node->getClassReflection()->is(self::MIGRATION_CLASS)) {
            return [];
        }

        $this->expressions     = [];
        $this->scope           = $scope;
        $this->classReflection = $node->getClassReflection();
        $this->stmts           = $method->stmts;

        /** @var list<MethodCall> $methodCalls */
        $methodCalls = $this->nodeFinder->findInstanceOf($method->stmts, MethodCall::class);

        $sqlTemplates  = $this->collectSqlTemplates($methodCalls);
        $createdTables = $this->collectCreatedTables($methodCalls, $sqlTemplates);

        $errors = [
            ...$this->checkSqlForeignKeys($sqlTemplates, $createdTables),
            ...$this->checkSchemaForeignKeys($methodCalls, $createdTables),
        ];

        $this->expressions = [];
        $this->stmts       = [];

        return $errors;
    }

    /**
     * @param list<MethodCall> $methodCalls
     *
     * @return list<array{string, int}> SQL template and line of each addSql() call
     */
    private function collectSqlTemplates(array $methodCalls): array
    {
        $templates = [];

        foreach ($methodCalls as $methodCall) {
            if (!$this->isThisCall($methodCall, 'addSql') || [] === $methodCall->getArgs()) {
                continue;
            }

            $templates[] = [$this->buildSqlTemplate($methodCall->getArgs()[0]->value), $methodCall->getStartLine()];
        }

        return $templates;
    }

    /**
     * @param list<MethodCall>         $methodCalls
     * @param list<array{string, int}> $sqlTemplates
     *
     * @return array<string, true> normalized names of the tables created in this method
     */
    private function collectCreatedTables(array $methodCalls, array $sqlTemplates): array
    {
        $createdTables = [];

        foreach ($sqlTemplates as [$template]) {
            preg_match_all(self::SQL_CREATE_TABLE_PATTERN, $template, $matches);

            foreach ($matches[1] as $tableName) {
                $createdTables[$this->normalizeTableName($this->resolveTemplate($tableName))] = true;
            }
        }

        foreach ($methodCalls as $methodCall) {
            if ($this->isMethodNamed($methodCall, 'createTable') && [] !== $methodCall->getArgs()) {
                $createdTables[$this->normalizeTableName($this->describeTable($methodCall->getArgs()[0]->value))] = true;
            }
        }

        return $createdTables;
    }

    /**
     * @param list<array{string, int}> $sqlTemplates
     * @param array<string, true>      $createdTables
     *
     * @return list<\PHPStan\Rules\IdentifierRuleError>
     */
    private function checkSqlForeignKeys(array $sqlTemplates, array $createdTables): array
    {
        $errors = [];

        foreach ($sqlTemplates as [$template, $line]) {
            preg_match_all(self::SQL_FOREIGN_KEY_PATTERN, $template, $matches, PREG_SET_ORDER);

            foreach ($matches as [, $column, $referencedTable, $referencedColumn]) {
                $referencedTable = $this->resolveTemplate($referencedTable);

                if (isset($createdTables[$this->normalizeTableName($referencedTable)])) {
                    continue;
                }

                $hardCodedType = $this->findHardCodedSqlType($sqlTemplates, $column);

                if (null !== $hardCodedType) {
                    $errors[] = $this->buildError($column, $referencedTable, $referencedColumn, $hardCodedType, $line);
                }
            }
        }

        return $errors;
    }

    /**
     * @param list<MethodCall>    $methodCalls
     * @param array<string, true> $createdTables
     *
     * @return list<\PHPStan\Rules\IdentifierRuleError>
     */
    private function checkSchemaForeignKeys(array $methodCalls, array $createdTables): array
    {
        $columnTypes = $this->collectHardCodedSchemaColumnTypes($methodCalls);

        if ([] === $columnTypes) {
            return [];
        }

        $errors = [];

        foreach ($methodCalls as $methodCall) {
            $args = $methodCall->getArgs();

            if (!$this->isMethodNamed($methodCall, 'addForeignKeyConstraint') || count($args) < 3) {
                continue;
            }

            $referencedTable = $this->resolveSchemaTable($args[0]->value);

            if (null === $referencedTable || isset($createdTables[$this->normalizeTableName($referencedTable)])) {
                continue;
            }

            $localColumns      = $this->getStringItems($args[1]->value);
            $referencedColumns = $this->getStringItems($args[2]->value);

            foreach ($localColumns as $index => $column) {
                if (isset($columnTypes[$column])) {
                    $errors[] = $this->buildError($column, $referencedTable, $referencedColumns[$index] ?? 'id', $columnTypes[$column], $methodCall->getStartLine());
                }
            }
        }

        return $errors;
    }

    /**
     * @param list<MethodCall> $methodCalls
     *
     * @return array<string, string> hard-coded type of each integer column added with addColumn()
     */
    private function collectHardCodedSchemaColumnTypes(array $methodCalls): array
    {
        $columnTypes = [];

        foreach ($methodCalls as $methodCall) {
            $args = $methodCall->getArgs();

            $column = [] !== $args ? $this->getConstantString($args[0]->value) : null;

            if (!$this->isMethodNamed($methodCall, 'addColumn') || count($args) < 2 || null === $column) {
                continue;
            }

            $type = $this->getSchemaIntegerType($args[1]->value);

            if (null === $type) {
                continue;
            }

            $unsigned = $this->getUnsignedOption(isset($args[2]) ? $args[2]->value : null);

            // a non-literal "unsigned" option is read from the referenced column
            if (null === $unsigned) {
                continue;
            }

            $columnTypes[$column] = $type.($unsigned ? ' unsigned' : '');
        }

        return $columnTypes;
    }

    private function getSchemaIntegerType(Expr $type): ?string
    {
        if ($type instanceof String_) {
            $name = strtolower($type->value);

            return in_array($name, self::SCHEMA_INTEGER_TYPES, true) ? $name : null;
        }

        // Types::INTEGER or Types::BIGINT
        if ($type instanceof ClassConstFetch && $type->class instanceof Name && 'Types' === $type->class->getLast() && $type->name instanceof Identifier) {
            $name = strtolower($type->name->toString());

            return in_array($name, self::SCHEMA_INTEGER_TYPES, true) ? $name : null;
        }

        return null;
    }

    /**
     * Returns the literal "unsigned" option, false when it is missing (Doctrine creates a signed column then), or null
     * when the value is computed.
     */
    private function getUnsignedOption(?Expr $options): ?bool
    {
        if (null === $options) {
            return false;
        }

        if (!$options instanceof Array_) {
            return null;
        }

        foreach ($options->items as $item) {
            if (!$item->key instanceof String_ || 'unsigned' !== $item->key->value) {
                continue;
            }

            if ($item->value instanceof ConstFetch && in_array($item->value->name->toLowerString(), ['true', 'false'], true)) {
                return 'true' === $item->value->name->toLowerString();
            }

            return null;
        }

        return false;
    }

    /**
     * Returns the referenced table of addForeignKeyConstraint(), or null when it is a table created in this method.
     */
    private function resolveSchemaTable(Expr $table): ?string
    {
        $assigned = $table instanceof Variable ? $this->findSingleAssignment($table) : null;

        if (!$assigned instanceof MethodCall || [] === $assigned->getArgs()) {
            return $this->describeTable($table);
        }

        if ($this->isMethodNamed($assigned, 'createTable')) {
            return null;
        }

        if ($this->isMethodNamed($assigned, 'getTable')) {
            return $this->describeTable($assigned->getArgs()[0]->value);
        }

        return $this->describeTable($table);
    }

    /**
     * Returns the value assigned to a variable in up(), when it is assigned exactly once.
     */
    private function findSingleAssignment(Variable $variable): ?Expr
    {
        if (!is_string($variable->name)) {
            return null;
        }

        $variableName = $variable->name;

        /** @var list<Assign> $assigns */
        $assigns = $this->nodeFinder->find(
            $this->stmts,
            fn (Node $node): bool => $node instanceof Assign && $node->var instanceof Variable && $node->var->name === $variableName
        );

        return 1 === count($assigns) ? $assigns[0]->expr : null;
    }

    private function getConstantString(Expr $expr): ?string
    {
        if ($expr instanceof String_) {
            return $expr->value;
        }

        $constantStrings = $this->scope->getType($expr)->getConstantStrings();

        return 1 === count($constantStrings) ? $constantStrings[0]->getValue() : null;
    }

    /**
     * @return list<string>
     */
    private function getStringItems(Expr $expr): array
    {
        if (!$expr instanceof Array_) {
            return [];
        }

        $values = [];

        foreach ($expr->items as $item) {
            $value = $this->getConstantString($item->value);

            if (null !== $value) {
                $values[] = $value;
            }
        }

        return $values;
    }

    /**
     * @param list<array{string, int}> $sqlTemplates
     */
    private function findHardCodedSqlType(array $sqlTemplates, string $column): ?string
    {
        $pattern = sprintf(self::SQL_COLUMN_DEFINITION_PATTERN, preg_quote($column, '/'));

        foreach ($sqlTemplates as [$template]) {
            if (preg_match($pattern, $template, $match)) {
                return strtoupper($match[1].($match[2] ?? ''));
            }
        }

        return null;
    }

    /**
     * Turns SQL built from strings into one string. Each part that is computed at runtime becomes a {{index}}
     * placeholder that points to its expression.
     */
    private function buildSqlTemplate(Expr $expr): string
    {
        if ($expr instanceof String_) {
            return $expr->value;
        }

        if ($expr instanceof InterpolatedString) {
            $template = '';

            foreach ($expr->parts as $part) {
                $template .= $part instanceof InterpolatedStringPart ? $part->value : $this->buildSqlTemplate($part);
            }

            return $template;
        }

        if ($expr instanceof Concat) {
            return $this->buildSqlTemplate($expr->left).$this->buildSqlTemplate($expr->right);
        }

        if ($expr instanceof FuncCall && $expr->name instanceof Name && 'sprintf' === $expr->name->toLowerString()) {
            $args = $expr->getArgs();

            if ([] !== $args && $args[0]->value instanceof String_) {
                return $this->buildSprintfTemplate($args[0]->value->value, array_slice($args, 1));
            }
        }

        $this->expressions[] = $expr;

        return '{{'.(count($this->expressions) - 1).'}}';
    }

    /**
     * @param Node\Arg[] $args
     */
    private function buildSprintfTemplate(string $format, array $args): string
    {
        $nextIndex = 0;

        return (string) preg_replace_callback(
            '/%(?:(\d+)\$)?[-+ 0]*\d*(?:\.\d+)?([a-zA-Z%])/',
            function (array $match) use ($args, &$nextIndex): string {
                if ('%' === $match[2]) {
                    return '%';
                }

                $index = '' !== $match[1] ? (int) $match[1] - 1 : $nextIndex++;

                return isset($args[$index]) ? $this->buildSqlTemplate($args[$index]->value) : $match[0];
            },
            $format
        );
    }

    /**
     * Replaces the placeholders in a table name from SQL with the table they stand for.
     */
    private function resolveTemplate(string $template): string
    {
        return (string) preg_replace_callback(
            '/\{\{(\d+)\}\}/',
            fn (array $match): string => $this->describeTable($this->expressions[(int) $match[1]]),
            str_replace('`', '', $template)
        );
    }

    /**
     * Describes a table expression as readable text: the prefix is left out, and a known table name is shown as is.
     */
    private function describeTable(Expr $expr): string
    {
        $constantString = $this->getConstantString($expr);

        if (null !== $constantString) {
            return $constantString;
        }

        if ($expr instanceof PropertyFetch && $this->isThisVariable($expr->var) && $expr->name instanceof Identifier && 'prefix' === $expr->name->toString()) {
            return '';
        }

        if ($expr instanceof Concat) {
            return $this->describeTable($expr->left).$this->describeTable($expr->right);
        }

        if ($expr instanceof InterpolatedString) {
            $name = '';

            foreach ($expr->parts as $part) {
                $name .= $part instanceof InterpolatedStringPart ? $part->value : $this->describeTable($part);
            }

            return $name;
        }

        if ($expr instanceof MethodCall && $this->isThisCall($expr, 'getPrefixedTableName')) {
            return [] !== $expr->getArgs() ? $this->describeTable($expr->getArgs()[0]->value) : $this->describeOwnTable($expr);
        }

        if ($expr instanceof Variable && is_string($expr->name) && !isset($this->resolvingVariables[$expr->name])) {
            $assigned = $this->findSingleAssignment($expr);

            if (null !== $assigned) {
                $this->resolvingVariables[$expr->name] = true;
                $tableName                             = $this->describeTable($assigned);
                unset($this->resolvingVariables[$expr->name]);

                return $tableName;
            }
        }

        return $this->printer->prettyPrintExpr($expr);
    }

    /**
     * getPrefixedTableName() without an argument returns the table of the migration's TABLE_NAME constant.
     */
    private function describeOwnTable(MethodCall $methodCall): string
    {
        if ($this->classReflection->hasConstant('TABLE_NAME')) {
            $constantStrings = $this->classReflection->getConstant('TABLE_NAME')->getValueType()->getConstantStrings();

            if (1 === count($constantStrings)) {
                return $constantStrings[0]->getValue();
            }
        }

        return $this->printer->prettyPrintExpr($methodCall);
    }

    private function normalizeTableName(string $tableName): string
    {
        return strtolower((string) preg_replace('/[\s`"\']/', '', $tableName));
    }

    private function buildError(string $column, string $referencedTable, string $referencedColumn, string $hardCodedType, int $line): \PHPStan\Rules\IdentifierRuleError
    {
        // a table that can't be named, e.g. $this->getTableName(), is shown as a placeholder in the suggested call
        $tableArgument = preg_match('/^\w+$/', $referencedTable) ? $referencedTable : '<table>';

        return RuleErrorBuilder::message(sprintf(
            self::ERROR_MESSAGE,
            $column,
            $referencedTable,
            $hardCodedType,
            $referencedTable,
            $referencedColumn,
            $tableArgument,
            $referencedColumn
        ))
            ->identifier('mautic.migrationForeignKeyColumnType')
            ->line($line)
            ->build();
    }

    private function isMethodNamed(MethodCall $methodCall, string $name): bool
    {
        return $methodCall->name instanceof Identifier && $methodCall->name->toLowerString() === strtolower($name);
    }

    private function isThisCall(MethodCall $methodCall, string $name): bool
    {
        return $this->isMethodNamed($methodCall, $name) && $this->isThisVariable($methodCall->var);
    }

    private function isThisVariable(Expr $expr): bool
    {
        return $expr instanceof Variable && 'this' === $expr->name;
    }
}
