<?php

declare(strict_types=1);

namespace Phan\Analysis;

use Phan\CodeBase;
use Phan\CodeBase\InheritedMethodLink;
use Phan\Issue;
use Phan\Language\Element\Clazz;
use Phan\Language\Element\Method;

/**
 * This verifies that the inherited abstract methods are all implemented on non-abstract classes.
 * NOTE: This step must be run after adding methods from this class and each of its ancestors.
 */
class AbstractMethodAnalyzer
{

    /**
     * Check to see if signatures match
     */
    public static function analyzeAbstractMethodsAreImplemented(
        CodeBase $code_base,
        Clazz $class
    ): void {
        // Don't worry about internal classes
        if ($class->isPHPInternal()) {
            return;
        }
        // Don't worry about traits or abstract classes, those can have abstract methods
        if ($class->isAbstract() || $class->isTrait() || $class->isInterface()) {
            return;
        }
        foreach ($class->getMethodEntryMap($code_base) as $lowercase_name => $method) {
            if ($method instanceof InheritedMethodLink) {
                // A lazily inherited method (see LazyInheritedMethods): its template has the flags, signature and file of the copy
                $method = $method->registry->templateOf($method, (string)$lowercase_name);
            }
            // A method of an interface from an (at)method or (at)mixin tag is marked abstract, but the tag is documentation:
            // the class does not have to declare the method.
            // (When another interface declares a real abstract method with the same name, the tag's method can be the one
            // that the class inherited, so look for that real method.)
            if ($method->isAbstract() && $method->isFromPHPDoc()) {
                $method = self::findUnimplementedRealAbstractMethod($code_base, $class, $method->getName()) ?? $method;
            }
            if ($method->isAbstract() && !$method->isFromPHPDoc()) {
                if ($method->isPHPInternal()) {
                    Issue::maybeEmit(
                        $code_base,
                        $class->getContext(),
                        Issue::ClassContainsAbstractMethodInternal,
                        $class->getFileRef()->getLineNumberStart(),
                        (string)$class->getFQSEN(),
                        self::toRealSignature($method)
                    );
                } else {
                    Issue::maybeEmit(
                        $code_base,
                        $class->getContext(),
                        Issue::ClassContainsAbstractMethod,
                        $class->getFileRef()->getLineNumberStart(),
                        (string)$class->getFQSEN(),
                        self::toRealSignature($method),
                        $method->getFileRef()->getFile(),
                        $method->getFileRef()->getLineNumberStart()
                    );
                }
            }
        }
    }

    /**
     * Returns a real abstract method named $name that an ancestor of $class declares,
     * or null if there is none or an ancestor declares a real method with that name that is not abstract and not private.
     */
    private static function findUnimplementedRealAbstractMethod(CodeBase $code_base, Clazz $class, string $name): ?Method
    {
        $result = null;
        foreach ($class->getAncestorClassListRecursive($code_base) as $ancestor) {
            if (!$ancestor->hasMethodWithName($code_base, $name, true)) {
                continue;
            }
            $ancestor_method = $ancestor->getMethodByName($code_base, $name);
            // (A private method of an ancestor does not implement a method of a subclass)
            if ($ancestor_method->isFromPHPDoc() || $ancestor_method->isPrivate() || $ancestor_method->getDefiningFQSEN()->getFullyQualifiedClassName() !== $ancestor->getFQSEN()) {
                continue;
            }
            if (!$ancestor_method->isAbstract()) {
                return null;
            }
            $result ??= $ancestor_method;
        }
        return $result;
    }

    private static function toRealSignature(Method $method): string
    {
        $fqsen = $method->getDefiningFQSEN();
        $result = \sprintf(
            "%s::%s%s(%s)",
            (string) $fqsen->getFullyQualifiedClassName(),
            $method->returnsRef() ? '&' : '',
            $fqsen->getName(),
            $method->getRealParameterStubText()
        );
        $return_type = $method->getRealReturnType();
        if (!$return_type->isEmpty()) {
            $result .= ': ' . $return_type;
        }

        return $result;
    }
}
