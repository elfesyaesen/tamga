<?php

declare(strict_types=1);

namespace Tamga\Tests;

use PHPUnit\Framework\TestCase as BaseTestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionParameter;

/**
 * `public-api.txt` lists everything the version number makes a promise about:
 * all public members outside `Tamga\Internal` that are not `@internal`.
 *
 * A failure here means that the public API changed. If that is intended, run
 * the tests with `UPDATE_API=1` and commit the new list: added lines need a
 * minor release, removed or changed lines a major one.
 */
final class PublicApiTest extends BaseTestCase
{
    private const LIST = __DIR__ . '/public-api.txt';

    public function testThePublicApiIsUnchanged(): void
    {
        $api = '';

        foreach (['' => '', 'Exception/' => 'Exception\\'] as $dir => $namespace) {
            foreach (glob(__DIR__ . '/../src/' . $dir . '*.php') ?: [] as $file) {
                $name = 'Tamga\\' . $namespace . basename($file, '.php');
                self::assertTrue(class_exists($name) || interface_exists($name), $name);
                $api .= self::describe(new ReflectionClass($name));
            }
        }

        if (getenv('UPDATE_API') === '1') {
            file_put_contents(self::LIST, $api);
        }

        self::assertStringEqualsFile(self::LIST, $api);
    }

    /** @param ReflectionClass<object> $class */
    private static function describe(ReflectionClass $class): string
    {
        if (self::internal($class->getDocComment())) {
            return '';
        }

        $parents = $class->getInterfaceNames();
        sort($parents);
        $parent = $class->getParentClass();

        if ($parent !== false) {
            array_unshift($parents, $parent->getName());
        }

        $lines = [];

        foreach ($class->getReflectionConstants() as $constant) {
            if ($constant->isPublic() && !self::internal($constant->getDocComment()) && $constant->getDeclaringClass()->getName() === $class->getName()) {
                $lines[] = 'const ' . $constant->getName();
            }
        }

        foreach ($class->getProperties() as $property) {
            if ($property->isPublic() && !self::internal($property->getDocComment()) && $property->getDeclaringClass()->getName() === $class->getName()) {
                $lines[] = ($property->isReadOnly() ? 'readonly ' : '') . self::type((string) $property->getType(), $class) . ' $' . $property->getName();
            }
        }

        foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if (!self::internal($method->getDocComment()) && $method->getDeclaringClass()->getName() === $class->getName()) {
                $parameters = array_map(static fn (ReflectionParameter $p): string => self::parameter($p, $class), $method->getParameters());
                $type       = (string) $method->getReturnType();
                $lines[]    = ($method->isStatic() ? 'static ' : '') . $method->getName() . '(' . implode(', ', $parameters) . ')'
                    . ($type === '' ? '' : ': ' . self::type($type, $class));
            }
        }

        sort($lines);

        return $class->getName() . ($parents === [] ? '' : ' : ' . implode(', ', $parents)) . "\n"
            . implode('', array_map(static fn (string $line): string => '    ' . $line . "\n", $lines)) . "\n";
    }

    /** @param ReflectionClass<object> $class */
    private static function parameter(ReflectionParameter $parameter, ReflectionClass $class): string
    {
        $default = '';

        if ($parameter->isDefaultValueAvailable()) {
            $default = ' = ' . ($parameter->getDefaultValueConstantName() ?? json_encode($parameter->getDefaultValue(), JSON_THROW_ON_ERROR));
        }

        return ltrim(self::type((string) $parameter->getType(), $class) . ' $' . $parameter->getName() . $default);
    }

    /**
     * PHP 8.5 reports the class name where PHP 8.4 reports `self`.
     *
     * @param ReflectionClass<object> $class
     */
    private static function type(string $type, ReflectionClass $class): string
    {
        return (string) preg_replace('/(?<![\w\\\\])self(?!\w)/', addcslashes($class->getName(), '\\'), $type);
    }

    private static function internal(string|false $doc): bool
    {
        return $doc !== false && str_contains($doc, '@internal');
    }
}
