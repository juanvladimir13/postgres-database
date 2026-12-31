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
    }

    protected function tearDown(): void
    {
        Postgres::reset();
        \putenv('DB_SECURITY_ENVIRONMENT');
        \putenv('DB_HOST');
        \putenv('DB_PORT');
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
            ],
            [
                'd1' => '2024-01-15',
                'd2' => new \DateTimeImmutable('2024-02-20 14:30:00'),
                'd3' => 'not-a-date',
            ]
        );
        $this->assertSame('2024-01-15', $result['d1']);
        $this->assertSame('2024-02-20', $result['d2']);
        $this->assertSame('2024-05-01', $result['d3']);
        $this->assertNull($result['d4']);
    }

    public function testExtractDataValuesDatetime(): void
    {
        $result = Model::extractDataValues(
            [
                'ts1' => ['datatype' => DataType::DATETIME],
                'ts2' => ['datatype' => DataType::DATETIME],
                'ts3' => ['datatype' => DataType::DATETIME, 'nullable' => true],
            ],
            [
                'ts1' => '2024-01-15 10:30:00',
                'ts2' => new \DateTimeImmutable('2024-03-10 08:15:45'),
            ]
        );
        $this->assertSame('2024-01-15 10:30:00', $result['ts1']);
        $this->assertSame('2024-03-10 08:15:45', $result['ts2']);
        $this->assertNull($result['ts3']);
    }

    public function testExtractDataValuesArray(): void
    {
        $result = Model::extractDataValues(
            [
                'tags' => ['datatype' => DataType::ARRAY],
                'from_json' => ['datatype' => DataType::ARRAY],
                'fallback' => ['datatype' => DataType::ARRAY, 'default' => ['x']],
            ],
            [
                'tags' => ['a', 'b'],
                'from_json' => '["c","d"]',
                'fallback' => 'a,b',
            ]
        );
        $this->assertSame(['a', 'b'], $result['tags']);
        $this->assertSame(['c', 'd'], $result['from_json']);
        $this->assertSame(['x'], $result['fallback']);
    }

    public function testExtractDataValuesJson(): void
    {
        $result = Model::extractDataValues(
            [
                'meta' => ['datatype' => DataType::JSON],
                'from_array' => ['datatype' => DataType::JSON],
                'invalid' => ['datatype' => DataType::JSON],
                'with_default' => ['datatype' => DataType::JSON, 'default' => ['ok' => true]],
            ],
            [
                'meta' => '{"key":"value"}',
                'from_array' => ['a' => 1],
                'invalid' => '{bad json',
                'with_default' => 'invalid',
            ]
        );
        $this->assertSame('{"key":"value"}', $result['meta']);
        $this->assertSame('{"a":1}', $result['from_array']);
        $this->assertSame('{}', $result['invalid']);
        $this->assertSame('{"ok":true}', $result['with_default']);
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
            ],
            [
                'obj' => $std,
                'from_array' => ['k' => 'v'],
                'from_json' => '{"n":1}',
                'empty' => 'not-an-object',
            ]
        );
        $this->assertSame($std, $result['obj']);
        $this->assertInstanceOf(\stdClass::class, $result['from_array']);
        $this->assertSame('v', $result['from_array']->k);
        $this->assertInstanceOf(\stdClass::class, $result['from_json']);
        $this->assertSame(1, $result['from_json']->n);
        $this->assertInstanceOf(\stdClass::class, $result['empty']);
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

    // --- save / saveById / updateAndFind offline ---

    public function testSaveReturnsErrorWithoutInitializedIdErrorWhenOffline(): void
    {
        $model = new TestModel();
        $model->setValues(['name' => 'Alice']);
        $result = $model->save();
        $this->assertArrayHasKey('error', $result);
        $this->assertNotSame('', $result['error']);
    }

    public function testSaveReturnsErrorWhenNoValuesProvided(): void
    {
        $model = new TestModel();
        $this->assertSame(['error' => 'No values provided'], $model->save());
    }

    public function testSaveByIdReturnsErrorWhenOffline(): void
    {
        $model = new TestModel();
        $result = $model->saveById(0, 'custom_id', ['name' => 'Alice']);
        $this->assertArrayHasKey('error', $result);
        $this->assertNotSame('', $result['error']);
    }

    public function testUpdateAndFindReturnsErrorWhenOffline(): void
    {
        $model = new TestModel();
        $result = $model->updateAndFind(['name' => 'Bob'], ['id' => 1], 1);
        $this->assertArrayHasKey('error', $result);
        $this->assertNotSame('', $result['error']);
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
