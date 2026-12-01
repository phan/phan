<?php

namespace NS6073;

// A pseudo-type with a `-` in its name that Phan has no type of its own for (Larastan, PHPStan, Psalm)
// is read as the type that the last part of its name names, or as mixed. A class name cannot contain `-`.
class Widget {
    /** @var view-string */
    protected string $view = 'widgets.card';

    /** @var view-string|null */
    protected ?string $layout = null;

    /** @var view-string<Widget> */
    protected string $generic = 'widgets.card';

    /**
     * @param view-string $view
     * @param translation-string $label
     * @param html-escaped-string $html
     * @param non-empty-uppercase-string $upper
     * @param uppercase-string $maybe_empty
     * @param decimal-int-string $digits
     * @param literal-int $count
     * @param open-resource $handle
     * @param pure-callable $callback
     * @param pure-Closure $closure
     * @param pure-callable(int): string $typed_callback
     * @param non-empty-scalar $scalar
     * @param model-property<Widget> $property
     * @param class-string-map<T, T> $map
     * @param properties-of<Widget> $properties
     * @param stringable-object $stringable
     * @param list<view-string> $views
     * @param array{view: view-string, ttl?: literal-int} $options
     * @param \view-string $qualified
     * @param some-thing $unknown
     */
    public function render($view, $label, $html, $upper, $maybe_empty, $digits, $count, $handle, $callback, $closure, $typed_callback, $scalar, $property, $map, $properties, $stringable, $views, $options, $qualified, $unknown): void {
        '@phan-debug-var $view, $label, $html, $upper, $maybe_empty, $digits, $count, $handle, $callback, $closure, $typed_callback';
        '@phan-debug-var $scalar, $property, $map, $properties, $stringable, $views, $options, $qualified, $unknown';
    }

    /** @return view-string */
    public function viewName() {
        return 42;  // still reported: this is not a string
    }

    /** @return non-empty-uppercase-string */
    public function upperName() {
        return '';  // still reported: this is an empty string
    }
}

class Label {
    public function __toString(): string {
        return 'label';
    }
}

function test(Widget $w): void {
    $w->render('a', 'b', 'c', 'D', '', '1', 1, STDIN, 'strlen', fn() => 1, fn(int $x): string => "$x", 1, 'view', [], [], new Label(), ['a'], ['view' => 'a'], 'q', null);
    $w->render([], 'b', 'c', 'D', '', '1', 'not an int', STDIN, 'strlen', fn() => 1, fn(int $x): string => "$x", 1, 'view', [], [], new \ArrayObject(), ['a'], ['view' => 'a'], 'q', null);
}

/**
 * Text that is not a type is still reported.
 * @param view-string< $broken
 */
function broken($broken): void {}
