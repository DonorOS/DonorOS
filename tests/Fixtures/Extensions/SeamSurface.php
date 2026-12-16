<?php

declare(strict_types=1);

namespace Tests\Fixtures\Extensions;

use App\Services\Extensions\PublicSeams;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use ReflectionClass;
use ReflectionClassConstant;
use ReflectionIntersectionType;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use ReflectionType;
use ReflectionUnionType;
use Throwable;
use UnitEnum;

/**
 * What the public seams offer an extension, read from the code: each
 * promised class with its cases, constants, properties, and methods.
 *
 * `tests/Fixtures/Extensions/public-seams.php` is the same list as it was
 * promised, and `PublicSeamsTest` holds the two together.
 */
final class SeamSurface
{
    /**
     * @return array<string, list<string>>
     */
    public static function current(): array
    {
        $surface = [];

        foreach (self::classes() as $class) {
            $surface[$class] = self::offers(new ReflectionClass($class));
        }

        return $surface;
    }

    /**
     * Every promised class: the single ones, and each in a namespace that
     * is a seam in full.
     *
     * @return list<class-string>
     */
    public static function classes(): array
    {
        $classes = PublicSeams::CLASSES;

        foreach (PublicSeams::NAMESPACES as $namespace) {
            foreach (File::allFiles(app_path(str_replace('\\', '/', Str::after($namespace, 'App\\')))) as $file) {
                /** @var class-string $class */
                $class = $namespace.'\\'.str_replace('/', '\\', Str::beforeLast($file->getRelativePathname(), '.php'));

                $classes[] = $class;
            }
        }

        sort($classes);

        return $classes;
    }

    /**
     * @param  ReflectionClass<object>  $class
     * @return list<string>
     */
    private static function offers(ReflectionClass $class): array
    {
        $offers = [];

        // What a class leaves open to the classes that extend or use it is offered too.
        $visible = $class->isFinal() || $class->isInterface()
            ? ReflectionMethod::IS_PUBLIC
            : ReflectionMethod::IS_PUBLIC | ReflectionMethod::IS_PROTECTED;

        foreach ($class->getReflectionConstants(ReflectionClassConstant::IS_PUBLIC) as $constant) {
            if ($constant->getDeclaringClass()->getName() !== $class->getName()) {
                continue;
            }

            $value = $constant->getValue();

            $offers[] = $constant->isEnumCase() && $value instanceof UnitEnum
                ? 'case '.$constant->getName().(property_exists($value, 'value') ? ' = '.var_export($value->value, true) : '')
                : 'const '.$constant->getName();
        }

        foreach ($class->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->getDeclaringClass()->getName() === $class->getName() && ! $property->isPromoted() && ! $class->isEnum()) {
                $offers[] = ($property->isStatic() ? 'static ' : '').'$'.$property->getName().': '.(self::type($property->getType(), $class) ?? 'mixed');
            }
        }

        foreach ($class->getMethods($visible) as $method) {
            if ($method->getDeclaringClass()->getName() !== $class->getName() || $method->isInternal()) {
                continue;
            }

            // A constructor is offered only where an extension is the one to call it.
            if ($method->isConstructor() && ! $class->isReadOnly() && ! $class->isSubclassOf(Throwable::class)) {
                continue;
            }

            $offers[] = self::signature($method, $class);
        }

        return $offers;
    }

    /**
     * @param  ReflectionClass<object>  $class
     */
    private static function signature(ReflectionMethod $method, ReflectionClass $class): string
    {
        $parameters = array_map(
            fn (ReflectionParameter $parameter): string => ($parameter->getType() === null ? '' : self::type($parameter->getType(), $class).' ')
                .($parameter->isPassedByReference() ? '&' : '')
                .($parameter->isVariadic() ? '...' : '')
                .'$'.$parameter->getName()
                .($parameter->isOptional() && ! $parameter->isVariadic() ? ' = default' : ''),
            $method->getParameters(),
        );

        return ($method->isAbstract() && ! $class->isInterface() ? 'abstract ' : '')
            .($method->isProtected() ? 'protected ' : '')
            .($method->isStatic() ? 'static ' : '')
            .$method->getName().'('.implode(', ', $parameters).')'
            .($method->getReturnType() === null ? '' : ': '.self::type($method->getReturnType(), $class));
    }

    /**
     * A type as it is written, the same on every version of PHP. A class
     * that names itself is `self`: PHP 8.4 reports the word and later
     * versions the class, and a seam's record must not depend on which.
     *
     * @param  ReflectionClass<object>  $class
     */
    private static function type(?ReflectionType $type, ReflectionClass $class, bool $nested = false): ?string
    {
        if ($type === null) {
            return null;
        }

        if ($type instanceof ReflectionNamedType) {
            $name = in_array($type->getName(), ['self', $class->getName()], true) ? 'self' : $type->getName();
            $nullable = ! $nested && $type->allowsNull() && ! in_array($name, ['mixed', 'null'], true);

            return ($nullable ? '?' : '').$name;
        }

        if ($type instanceof ReflectionUnionType || $type instanceof ReflectionIntersectionType) {
            $parts = array_map(fn (ReflectionType $part): string => (string) self::type($part, $class, nested: true), $type->getTypes());
            $joined = implode($type instanceof ReflectionUnionType ? '|' : '&', $parts);

            return $nested ? "({$joined})" : $joined;
        }

        return (string) $type;
    }
}
