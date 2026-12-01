<?php
namespace NS6106;
interface Dim {}
interface Workflow {}
interface Other {}
final class W {
    /**
     * @template T of Dim
     * @param Workflow&T $object
     */
    public function outer(Workflow $object): void { $this->inner($object); }
    /**
     * @template T of Dim
     * @param Workflow&T $object
     */
    private function inner(Workflow $object): void { echo \spl_object_id($object); }
    /**
     * @template U of Other
     * @param Workflow&U $object
     */
    public function bad(Workflow $object): void { $this->inner($object); }  // still reported: U is not a Dim
    /**
     * @param int&Workflow $object
     */
    public function impossible($object): void { echo \spl_object_id($object); }  // still reported
}
final class Fin {}
/**
 * @template T of int
 * @param T&string $value
 */
function impossibleBound($value): void { echo \gettype($value); }  // still reported: int and string are disjoint
/**
 * @template T of Fin
 * @param T&Workflow $value
 */
function impossibleFinal($value): void { echo \gettype($value); }  // still reported: Fin is final and does not implement Workflow
/**
 * @template T
 * @param T&Workflow $value
 */
function unbounded($value): void { echo \gettype($value); }
/**
 * @template T of int|string
 * @param T&string $value
 */
function unionBound($value): void { echo \gettype($value); }
