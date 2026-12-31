<?php

declare(strict_types=1);

namespace Tests;

use PGDatabase\Models\DataType;
use PGDatabase\Models\Model;
use PGDatabase\Postgres;
use PHPUnit\Framework\TestCase;

class TestModel extends Model
{
    protected string $TABLE_NAME = 'test_table';

    public function setEditAbleFlag(bool $flag): void
    {
        $this->EDITABLE = $flag;
    }

    public function setSoftDeleteFlag(bool $flag): void
    {
        $this->SOFT_DELETE = $flag;
    }

    public function setOrderByColumns(string $columns): void
    {
        $this->ORDER_BY_COLUMNS = $columns;
    }

    /** @param list<string> $columns */
    public function setGuardedColumns(array $columns): void
    {
        $this->GUARDED_COLUMNS = $columns;
    }

    /** @param list<string> $columns */
    public function setHiddenColumns(array $columns): void
    {
        $this->HIDDEN_COLUMNS = $columns;
    }

    /** @param list<string> $columns */
    public function setAllowedColumns(array $columns): void
    {
        $this->ALLOWED_COLUMNS = $columns;
    }

    public function setId(int $id): void
    {
        $this->id = $id;
    }

    public function setRequest(array $request): void
    {
        $this->id = (int) ($request['id'] ?? 0);
        $this->setValues(self::extractDataValues([
            'name' => ['datatype' => DataType::STRING],
            'age' => ['datatype' => DataType::INT],
        ], $request));
    }

    public function getData(): array
    {
        return $this->getValues();
    }
}

class ModelTest extends TestCase
{
    protected function setUp(): void
    {
        Postgres::reset();
        \putenv('DB_SECURITY_ENVIRONMENT=true');
        \putenv('DB_HOST=127.0.0.1');
        \putenv('DB_PORT=5432');
        \putenv('LOG_TRANSACTIONS_ENABLED=false');
    }

    protected function tearDown(): void
    {
        Postgres::reset();
        \putenv('DB_SECURITY_ENVIRONMENT');
        \putenv('DB_HOST');
        \putenv('DB_PORT');
        \putenv('LOG_TRANSACTIONS_ENABLED');
    }

    // --- extractDataValues ---

    public function testExtractDataValuesString(): void
    {
        $result = Model::extractDataValues(
            ['name' => ['datatype' => DataType::STRING]],
            ['name' => '  Hello World  ']
        );
        $this->assertSame('Hello World', $result['name']);
    }

    public function testExtractDataValuesStringWithNonStringRawValue(): void
    {
        $result = Model::extractDataValues(
            ['name' => ['datatype' => DataType::STRING, 'default' => '  fallback  ']],
            ['name' => 123]
        );
        $this->assertSame('fallback', $result['name']);
    }

    public function testExtractDataValuesStringStripsNulAndAppliesMaxLength(): void
    {
        $result = Model::extractDataValues(
            ['name' => ['datatype' => DataType::STRING, 'max_length' => 5]],
            ['name' => "ab\0cdefg"]
        );
        $this->assertSame('abcde', $result['name']);
    }

    public function testExtractDataValuesInt(): void
    {
        $result = Model::extractDataValues(
            ['age' => ['datatype' => DataType::INT]],
            ['age' => '42']
        );
        $this->assertSame(42, $result['age']);
    }

    public function testExtractDataValuesIntWithDefaultWhenMissing(): void
    {
        $result = Model::extractDataValues(
            ['age' => ['datatype' => DataType::INT, 'default' => 18]],
            []
        );
        $this->assertSame(18, $result['age']);
    }

    public function testExtractDataValuesIntWithNonNumericFallsBackToDefault(): void
    {
        $result = Model::extractDataValues(
            ['age' => ['datatype' => DataType::INT, 'default' => 0]],
            ['age' => 'abc']
        );
        $this->assertSame(0, $result['age']);
    }

    public function testExtractDataValuesFloat(): void
    {
        $result = Model::extractDataValues(
            ['price' => ['datatype' => DataType::FLOAT]],
            ['price' => '3.14']
        );
        $this->assertSame(3.14, $result['price']);
    }

    public function testExtractDataValuesBoolTrue(): void
    {
        $result = Model::extractDataValues(
            ['active' => ['datatype' => DataType::BOOL]],
            ['active' => 1]
        );
        $this->assertTrue($result['active']);
    }

    public function testExtractDataValuesBoolFalse(): void
    {
        $result = Model::extractDataValues(
            ['active' => ['datatype' => DataType::BOOL]],
            ['active' => 'false']
        );
        $this->assertFalse($result['active']);
    }

    public function testExtractDataValuesBoolWithDefault(): void
    {
        $result = Model::extractDataValues(
            ['active' => ['datatype' => DataType::BOOL, 'default' => true]],
            ['active' => 'invalid']
        );
        $this->assertTrue($result['active']);
    }

    public function testExtractDataValuesBoolWithEmptyStringAndDefaultTrue(): void
    {
        $result = Model::extractDataValues(
            ['active' => ['datatype' => DataType::BOOL, 'default' => true]],
            ['active' => '']
        );
        $this->assertTrue($result['active']);
    }

    public function testExtractDataValuesBoolWithArrayFallsBackToDefault(): void
    {
        $result = Model::extractDataValues(
            ['active' => ['datatype' => DataType::BOOL, 'default' => true]],
            ['active' => ['1']]
        );
        $this->assertTrue($result['active']);
    }

    public function testExtractDataValuesStringUpper(): void
    {
        $result = Model::extractDataValues(
            ['code' => ['datatype' => DataType::STRING_UPPER]],
            ['code' => '  hello  ']
        );
        $this->assertSame('HELLO', $result['code']);
    }

    public function testExtractDataValuesStringUpperWithNonStringUsesNormalizedDefault(): void
    {
        $result = Model::extractDataValues(
            ['code' => ['datatype' => DataType::STRING_UPPER, 'default' => '  abc  ']],
            ['code' => 123]
        );
        $this->assertSame('ABC', $result['code']);
    }

    public function testExtractDataValuesUtf8(): void
    {
        $result = Model::extractDataValues(
            ['text' => ['datatype' => DataType::UTF8]],
            ['text' => '  café  ']
        );
        $this->assertSame('café', $result['text']);
    }

    public function testExtractDataValuesUtf8FromIso88591(): void
    {
        $latin1 = "  caf\xe9  ";
        $result = Model::extractDataValues(
            ['text' => ['datatype' => DataType::UTF8]],
            ['text' => $latin1]
        );
        $this->assertSame('café', $result['text']);
    }

    public function testExtractDataValuesUtf8Upper(): void
    {
        $result = Model::extractDataValues(
            ['text' => ['datatype' => DataType::UTF8_UPPER]],
            ['text' => "  caf\xe9  "]
        );
        $this->assertSame('CAFÉ', $result['text']);
    }

    public function testExtractDataValuesDefaultDataTypeIsString(): void
    {
        $result = Model::extractDataValues(
            ['name' => []],
            ['name' => '  text  ']
        );
        $this->assertSame('text', $result['name']);
    }

    public function testExtractDataValuesDate(): void
    {
        $result = Model::extractDataValues(
            [
                'd1' => ['datatype' => DataType::DATE],
                'd2' => ['datatype' => DataType::DATE],
                'd3' => ['datatype' => DataType::DATE, 'default' => '2024-05-01'],
                'd4' => ['datatype' => DataType::DATE, 'nullable' => true],
                'd5' => ['datatype' => DataType::DATE],
                'd6' => ['datatype' => DataType::DATE],
            ],
            [
                'd1' => '2024-01-15',
                'd2' => new \DateTimeImmutable('2024-02-20 14:30:00'),
                'd3' => '2024-02-31',
                'd5' => '+1000 years',
                'd6' => 'yesterday',
            ]
        );
        $this->assertSame('2024-01-15', $result['d1']);
        $this->assertSame('2024-02-20', $result['d2']);
        $this->assertSame('2024-05-01', $result['d3']);
        $this->assertNull($result['d4']);
        $this->assertSame('', $result['d5']);
        $this->assertSame('', $result['d6']);
    }

    public function testExtractDataValuesDatetime(): void
    {
        $result = Model::extractDataValues(
            [
                'ts1' => ['datatype' => DataType::DATETIME],
                'ts2' => ['datatype' => DataType::DATETIME],
                'ts3' => ['datatype' => DataType::DATETIME, 'nullable' => true],
                'ts4' => ['datatype' => DataType::DATETIME],
            ],
            [
                'ts1' => '2024-01-15 10:30:00',
                'ts2' => new \DateTimeImmutable('2024-03-10 08:15:45'),
                'ts4' => '2024-01-15T10:30:00+00:00',
            ]
        );
        $this->assertSame('2024-01-15 10:30:00', $result['ts1']);
        $this->assertSame('2024-03-10 08:15:45', $result['ts2']);
        $this->assertNull($result['ts3']);
        $this->assertSame('2024-01-15 10:30:00', $result['ts4']);
    }

    public function testExtractDataValuesArray(): void
    {
        $result = Model::extractDataValues(
            [
                'tags' => ['datatype' => DataType::ARRAY],
                'from_json' => ['datatype' => DataType::ARRAY],
                'fallback' => ['datatype' => DataType::ARRAY, 'default' => ['x']],
                'too_deep' => ['datatype' => DataType::ARRAY, 'max_depth' => 2],
            ],
            [
                'tags' => ['a', 'b'],
                'from_json' => '["c","d"]',
                'fallback' => 'a,b',
                'too_deep' => '[[[1]]]',
            ]
        );
        $this->assertSame(['a', 'b'], $result['tags']);
        $this->assertSame(['c', 'd'], $result['from_json']);
        $this->assertSame(['x'], $result['fallback']);
        $this->assertSame([], $result['too_deep']);
    }

    public function testExtractDataValuesJson(): void
    {
        $result = Model::extractDataValues(
            [
                'meta' => ['datatype' => DataType::JSON],
                'from_array' => ['datatype' => DataType::JSON],
                'invalid' => ['datatype' => DataType::JSON],
                'with_default' => ['datatype' => DataType::JSON, 'default' => ['ok' => true]],
                'inf_value' => ['datatype' => DataType::JSON],
                'bad_utf8' => ['datatype' => DataType::JSON],
                'too_deep' => ['datatype' => DataType::JSON, 'max_depth' => 2],
            ],
            [
                'meta' => '{"key":"value"}',
                'from_array' => ['a' => 1],
                'invalid' => '{bad json',
                'with_default' => 'invalid',
                'inf_value' => ['v' => INF],
                'bad_utf8' => ["\xB1\x31"],
                'too_deep' => '{"a":{"b":{"c":1}}}',
            ]
        );
        $this->assertSame('{"key":"value"}', $result['meta']);
        $this->assertSame('{"a":1}', $result['from_array']);
        $this->assertSame('{}', $result['invalid']);
        $this->assertSame('{"ok":true}', $result['with_default']);
        $this->assertSame('{}', $result['inf_value']);
        $this->assertSame('{}', $result['bad_utf8']);
        $this->assertSame('{}', $result['too_deep']);
    }

    public function testExtractDataValuesObject(): void
    {
        $std = new \stdClass();
        $std->name = 'Alice';

        $result = Model::extractDataValues(
            [
                'obj' => ['datatype' => DataType::OBJECT],
                'from_array' => ['datatype' => DataType::OBJECT],
                'from_json' => ['datatype' => DataType::OBJECT],
                'empty' => ['datatype' => DataType::OBJECT],
                'too_deep' => ['datatype' => DataType::OBJECT, 'max_depth' => 2],
            ],
            [
                'obj' => $std,
                'from_array' => ['k' => 'v'],
                'from_json' => '{"n":1}',
                'empty' => 'not-an-object',
                'too_deep' => '{"a":{"b":{"c":1}}}',
            ]
        );
        $this->assertSame($std, $result['obj']);
        $this->assertInstanceOf(\stdClass::class, $result['from_array']);
        $this->assertSame('v', $result['from_array']->k);
        $this->assertInstanceOf(\stdClass::class, $result['from_json']);
        $this->assertSame(1, $result['from_json']->n);
        $this->assertInstanceOf(\stdClass::class, $result['empty']);
        $this->assertEquals(new \stdClass(), $result['too_deep']);
    }

    public function testExtractDataValuesWithDefaultWhenMissing(): void
    {
        $result = Model::extractDataValues(
            ['name' => ['datatype' => DataType::STRING, 'default' => 'Guest']],
            []
        );
        $this->assertSame('Guest', $result['name']);
    }

    public function testExtractDataValuesNullablePreservesNull(): void
    {
        $result = Model::extractDataValues(
            [
                'name' => ['datatype' => DataType::STRING, 'nullable' => true],
                'age' => ['datatype' => DataType::INT, 'nullable' => true],
            ],
            ['name' => null]
        );
        $this->assertNull($result['name']);
        $this->assertNull($result['age']);
    }

    // --- getValues / setValues ---

    public function testGetValuesReturnsSetValues(): void
    {
        $model = new TestModel();
        $model->setValues(['name' => 'John']);
        $this->assertSame(['name' => 'John'], $model->getValues());
    }

    public function testGetValuesInitialState(): void
    {
        $model = new TestModel();
        $this->assertSame([], $model->getValues());
    }

    // --- setRequest ---

    public function testSetRequestWithData(): void
    {
        $model = new TestModel();
        $model->setRequest(['name' => '  Alice  ', 'age' => '30']);
        $this->assertSame('Alice', $model->getValues()['name']);
        $this->assertSame(30, $model->getValues()['age']);
    }

    // --- GUARDED / ALLOWED / HIDDEN columns ---

    public function testGuardedColumnsBlockMassAssignment(): void
    {
        $model = new TestModel();
        $model->setValues(['id' => 99, 'soft_delete' => true, 'editable' => false]);
        $this->assertSame(['error' => 'No values provided'], $model->save());
        $this->assertFalse($model->update(['id' => 99, 'soft_delete' => true], ['id' => 1]));
        $this->assertSame(
            ['error' => 'No values provided'],
            $model->updateAndFind(['editable' => false], ['id' => 1], 1)
        );
    }

    public function testAllowedColumnsRejectUnauthorizedColumn(): void
    {
        $model = new TestModel();
        $model->setAllowedColumns(['name', 'email']);

        $this->assertSame([], $model->find(1));
        $this->assertSame([], $model->find('Alice', 'name'));

        $this->expectException(\InvalidArgumentException::class);
        $model->find('hash', 'password_hash');
    }

    public function testAllowedColumnsRejectUnauthorizedSaveByIdColumn(): void
    {
        $model = new TestModel();
        $model->setAllowedColumns(['name']);

        $this->expectException(\InvalidArgumentException::class);
        $model->saveById(1, 'password_hash', ['name' => 'Alice']);
    }

    public function testAllowedColumnsRejectUnauthorizedOrderBy(): void
    {
        $model = new TestModel();
        $model->setAllowedColumns(['name']);
        $model->setOrderByColumns('password_hash DESC');

        $this->expectException(\InvalidArgumentException::class);
        $model->findAll();
    }

    public function testHiddenColumnsAreStripped(): void
    {
        $model = new TestModel();
        $model->setHiddenColumns(['password_hash', 'api_token']);

        $method = new \ReflectionMethod(Model::class, 'stripHiddenColumns');
        $filtered = $method->invoke($model, [
            'id' => 1,
            'name' => 'Alice',
            'password_hash' => 'secret',
            'api_token' => 'tok',
        ]);

        $this->assertSame(['id' => 1, 'name' => 'Alice'], $filtered);
    }

    // --- save / saveById / updateAndFind offline ---

    public function testSaveReturnsGenericErrorWhenOfflineAndDetailedInDebugMode(): void
    {
        $model = new TestModel();
        $model->setValues(['name' => 'Alice']);
        $this->assertSame(['error' => 'Database operation failed'], $model->save());

        Postgres::setDebugErrors(true);
        $result = $model->save();
        $this->assertArrayHasKey('error', $result);
        $this->assertNotSame('Database operation failed', $result['error']);
        $this->assertNotSame('', $result['error']);
    }

    public function testSaveReturnsErrorWhenNoValuesProvided(): void
    {
        $model = new TestModel();
        $this->assertSame(['error' => 'No values provided'], $model->save());
    }

    public function testSaveByIdReturnsPublicErrorWhenOffline(): void
    {
        $model = new TestModel();
        $this->assertSame(
            ['error' => 'Database operation failed'],
            $model->saveById(0, 'custom_id', ['name' => 'Alice'])
        );
    }

    public function testUpdateAndFindReturnsPublicErrorWhenOffline(): void
    {
        $model = new TestModel();
        $this->assertSame(
            ['error' => 'Database operation failed'],
            $model->updateAndFind(['name' => 'Bob'], ['id' => 1], 1)
        );
    }

    // --- find / findAll offline ---

    public function testFindReturnsEmptyArrayWhenNotConnected(): void
    {
        $model = new TestModel();
        $this->assertSame([], $model->find(1));
    }

    public function testFindWithNullValueReturnsEmptyArrayWhenNotConnected(): void
    {
        $model = new TestModel();
        $this->assertSame([], $model->find(null, 'deleted_at'));
    }

    public function testFindAndDeletedReturnsEmptyArrayWhenNotConnected(): void
    {
        $model = new TestModel();
        $this->assertSame([], $model->findAndDeleted(1));
    }

    public function testFindReturnsEmptyArrayWhenNotConnectedWithCustomColumn(): void
    {
        $model = new TestModel();
        $this->assertSame([], $model->find('admin', 'role'));
    }

    public function testFindAllReturnsEmptyArrayWhenNotConnected(): void
    {
        $model = new TestModel();
        $this->assertSame([], $model->findAll());
    }

    public function testFindAllAndDeletedReturnsEmptyArrayWhenNotConnected(): void
    {
        $model = new TestModel();
        $this->assertSame([], $model->findAllAndDeleted());
    }

    public function testFindAllRejectsInvalidOrderByClause(): void
    {
        $model = new TestModel();
        $model->setOrderByColumns('id; DROP TABLE users');
        $this->expectException(\InvalidArgumentException::class);
        $model->findAll();
    }

    // --- update / delete / restore / editable offline ---

    public function testUpdateReturnsFalseWhenNotConnected(): void
    {
        $model = new TestModel();
        $this->assertFalse($model->update(['name' => 'John'], ['id' => 1]));
    }

    public function testDeleteReturnsFalseWhenNotConnected(): void
    {
        $model = new TestModel();
        $this->assertFalse($model->delete(1));
    }

    public function testRestoreReturnsFalseWhenSoftDeleteDisabled(): void
    {
        $model = new TestModel();
        $model->setSoftDeleteFlag(false);
        $this->assertFalse($model->restore(1));
    }

    public function testRestoreReturnsFalseWhenNotConnected(): void
    {
        $model = new TestModel();
        $model->setSoftDeleteFlag(true);
        $this->assertFalse($model->restore(1));
    }

    public function testOnEditableReturnsFalseWhenEditableDisabled(): void
    {
        $model = new TestModel();
        $model->setEditAbleFlag(false);
        $this->assertFalse($model->onEditable(1));
    }

    public function testOffEditableReturnsFalseWhenEditableDisabled(): void
    {
        $model = new TestModel();
        $model->setEditAbleFlag(false);
        $this->assertFalse($model->offEditable(1));
    }
}
