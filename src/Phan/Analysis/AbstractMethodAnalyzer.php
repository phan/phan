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
     * Returns a real abstract method named $name that $class has to implement, or null if there is none:
     * the method that the nearest parent class has (declared there or taken from a trait that it uses, after
     * `insteadof`) decides. When no parent class has one, a real method of an interface is returned.
     *
     * A private method does not implement a method of a subclass, and a method of a trait that the class
     * that uses it declares again as abstract is not the one that the class has.
     */
    private static function findUnimplementedRealAbstractMethod(CodeBase $code_base, Clazz $class, string $name): ?Method
    {
        // An abstract method of a trait that the class uses itself is a method to implement,
        // unless a parent class has the method.
        $trait_method = self::realMethodOfTraits($code_base, $class, $name, 0);
        if ($trait_method && !$trait_method->isAbstract()) {
            return null;
        }
        $parent = $class;
        // (The depth is limited in case of a class that extends itself)
        for ($depth = 0; $depth < 100 && $parent->hasParentType(); $depth++) {
            try {
                $parent = $parent->getParentClass($code_base);
            } catch (\Exception) {
                break;
            }
            $method = self::realMethodOfClass($code_base, $parent, $name);
            if ($method) {
                return $method->isAbstract() ? $method : null;
            }
            if ($parent->hasMethodWithName($code_base, $name, true) && $parent->getMethodByName($code_base, $name)->isFromPHPDoc()) {
                // A doc comment tag stands in the place of the method that the parent class takes from a trait.
                $method = self::realMethodOfTraits($code_base, $parent, $name, 0);
                if ($method && !$method->isPrivate()) {
                    if (!$method->isAbstract()) {
                        return null;
                    }
                    $trait_method ??= $method;
                }
            }
        }
        if ($trait_method) {
            return $trait_method;
        }
        foreach ($class->getAncestorClassListRecursive($code_base) as $ancestor) {
            if (!$ancestor->isInterface()) {
                continue;
            }
            $method = self::realMethodOfClass($code_base, $ancestor, $name);
            if ($method) {
                return $method;
            }
        }
        return null;
    }

    /**
     * @return ?Method the real method named $name of a trait that $class uses (or that such a trait uses):
     * one that is not abstract if there is one, else an abstract one, else null
     */
    private static function realMethodOfTraits(CodeBase $code_base, Clazz $class, string $name, int $depth): ?Method
    {
        $result = null;
        foreach ($class->getTraitFQSENList() as $trait_fqsen) {
            if (!$code_base->hasClassWithFQSEN($trait_fqsen)) {
                continue;
            }
            if ($class->isTraitMethodHidden($trait_fqsen, $name)) {
                // Left out with `insteadof`.
                continue;
            }
            $trait = $code_base->getClassByFQSEN($trait_fqsen);
            $method = null;
            // The method may be taken under another name (`as`).
            foreach ([$name, $class->getTraitAliasSourceName($trait_fqsen, $name)] as $source_name) {
                if ($source_name === null || $method !== null) {
                    continue;
                }
                if ($trait->hasMethodWithName($code_base, $source_name, true)) {
                    $method = $trait->getMethodByName($code_base, $source_name);
                    if ($method->isFromPHPDoc()) {
                        $method = null;
                    }
                }
                if ($method === null && $depth < 20) {
                    $method = self::realMethodOfTraits($code_base, $trait, $source_name, $depth + 1);
                }
            }
            if ($method instanceof Method) {
                if (!$method->isAbstract()) {
                    return $method;
                }
                $result ??= $method;
            }
        }
        return $result;
    }

    /**
     * @return ?Method the method named $name that $class declares or takes from a trait, when it is not from
     * a doc comment and not private. Not one that it inherits from a parent class or an interface.
     */
    private static function realMethodOfClass(CodeBase $code_base, Clazz $class, string $name): ?Method
    {
        if (!$class->hasMethodWithName($code_base, $name, true)) {
            return null;
        }
        $method = $class->getMethodByName($code_base, $name);
        if ($method->isFromPHPDoc() || $method->isPrivate()) {
            return null;
        }
        $defining_fqsen = $method->getDefiningFQSEN()->getFullyQualifiedClassName();
        if ($defining_fqsen === $class->getFQSEN()) {
            return $method;
        }
        if ($code_base->hasClassWithFQSEN($defining_fqsen) && $code_base->getClassByFQSEN($defining_fqsen)->isTrait()) {
            return $method;
        }
        return null;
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
