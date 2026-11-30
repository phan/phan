<?php
// Passing $this to a parameter passed by reference of a global function:
// the type `static` of $this is resolved in the caller, not in the function.
namespace NS6067;

function set_breadcrumb(&$breadcrumb, &$argument): void {
    if (empty($argument->options['x'])) {
        return;
    }
    $breadcrumb[] = $argument->view;
    echo $argument->missingProperty;  // should warn
}

class Handler {
    /** @var array<string,mixed> */
    public $options = [];
    /** @var ?string */
    public $view = null;

    public function f(): void {
        $breadcrumb = [];
        set_breadcrumb($breadcrumb, $this);
        '@phan-debug-var $breadcrumb';
    }
}

function setByRef(&$value): void {
    $value = $value->getName();
}

class Named {
    public function getName(): string {
        return 'name';
    }

    public function g(): void {
        $self = $this;
        setByRef($self);
        '@phan-debug-var $self';
    }
}
