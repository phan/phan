<?php

declare(strict_types=1);

namespace Phan\Language\Element;

use Phan\Language\Context;
use Phan\Language\FQSEN\FullyQualifiedClassName;

/**
 * A ClassAliasRecord represents the information Phan parsed from calls
 * to class_alias() within the codebase (FQSEN and location of alias creation)
 *
 * The original class is mapped to a set of ClassAliasRecord
 * @phan-immutable
 */
class ClassAliasRecord
{

    /** @var FullyQualifiedClassName the FQSEN of the alias that will be created. */
    public $alias_fqsen;

    /** @var Context - the context of the class_alias() call */
    public $context;

    /** @var int - the line number of the class_alias() call */
    public $lineno;

    /**
     * @var bool - true if a plugin registered the alias (CodeBase::addClassAliasFromPlugin()): it is only created when it is valid,
     * without issues, since the classes can change after it was registered (daemon mode, language server)
     */
    public $is_from_plugin;

    public function __construct(FullyQualifiedClassName $alias_fqsen, Context $context, int $lineno, bool $is_from_plugin = false)
    {
        $this->alias_fqsen = $alias_fqsen;
        $this->context = $context;
        $this->lineno = $lineno;
        $this->is_from_plugin = $is_from_plugin;
    }
}
