<?php

declare(strict_types=1);

namespace Medas\RestRequestHandlerTest\Functional\Serializers;

use Medas\Core\Types\Relation;
use Medas\RestRequestHandler\{Exceptions\InvalidEnumValue, Serializers\RestSerializer};
use Medas\RestRequestHandlerTest\MockUps\Enums\{Colour, Size};
use PHPUnit\Framework\{Attributes\DataProvider, TestCase};

// An enum value in a request is one of the enum's cases, or the request is refused as
// a bad request: a value that is no case used to throw a server error.
class EnumUnserializationTest extends TestCase
{
    public static function intCases(): array
    {
        return [
            'number' => [2, Colour::Green],
            'number as text' => ['2', Colour::Green],
        ];
    }

    public static function notIntCases(): array
    {
        return [
            'no case' => [0],
            'no case as text' => ['3'],
            'text' => ['abc'],
            'number followed by text' => ['1abc'],
            'float' => [1.0],
            'bool' => [true],
            'array' => [[1]],
        ];
    }

    public static function stringCases(): array
    {
        return [
            'text' => ['l', Size::Large],
        ];
    }

    public static function notStringCases(): array
    {
        return [
            'no case' => ['m'],
            'case in other casing' => ['L'],
            'number' => [1],
            'array' => [['s']],
        ];
    }

    #[DataProvider('intCases')]
    public function testAnIntBackedCaseIsRead(mixed $value, Colour $expected): void
    {
        self::assertSame($expected, $this->unserialize($value, Colour::class));
    }

    #[DataProvider('notIntCases')]
    public function testAnythingElseForAnIntBackedEnumIsRefused(mixed $value): void
    {
        $this->expectException(InvalidEnumValue::class);
        $this->unserialize($value, Colour::class);
    }

    #[DataProvider('stringCases')]
    public function testAStringBackedCaseIsRead(mixed $value, Size $expected): void
    {
        self::assertSame($expected, $this->unserialize($value, Size::class));
    }

    #[DataProvider('notStringCases')]
    public function testAnythingElseForAStringBackedEnumIsRefused(mixed $value): void
    {
        $this->expectException(InvalidEnumValue::class);
        $this->unserialize($value, Size::class);
    }

    public function testARefusalNamesTheEnumAndTheValue(): void
    {
        try {
            $this->unserialize(0, Colour::class);

            self::fail('Expected InvalidEnumValue');
        }
        catch (InvalidEnumValue $exception) {
            self::assertSame(['Colour', '0'], $exception->parameters());
            self::assertSame('invalid-enum-value', $exception->messageIdentifier());
        }
    }

    private function unserialize(mixed $value, string $enum): mixed
    {
        return service(RestSerializer::class)->unserialize($value, new Relation($enum));
    }
}
