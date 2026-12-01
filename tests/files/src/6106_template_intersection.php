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
