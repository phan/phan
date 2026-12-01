<?php
/** @property-read array<string,mixed> $raw */
trait RawTrait6102 {
    public function getRaw(): array { return $this->raw; }
}
final readonly class Dto6102 {
    use RawTrait6102;
    public function __construct(public array $raw) {}
}
/** @property \stdClass $stream */
trait StreamTrait6102 {
    public function getStream(): \stdClass { return $this->stream; }
}
final readonly class Stream6102 {
    use StreamTrait6102;
    public function __construct(public \stdClass $stream) {}
}
// A real non-readonly property is still reported.
trait RealTrait6102 {
    public int $count = 0;
}
readonly class Bad6102 {
    use RealTrait6102;
}
echo count((new Dto6102(['a' => 1]))->getRaw()), "\n";
