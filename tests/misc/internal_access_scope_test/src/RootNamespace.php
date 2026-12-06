<?php
// The same root namespace as acme/lib (compared case-insensitively), in a file of the project: not reported.
namespace acme\Ext;

use Acme\Lib\Internals\Helper;
use Acme\Lib\Tool;

class UsesParts {
    use \Acme\Lib\Parts;
}

class ExtendsPending extends \Acme\Lib\Arch\Pending {
}

function sameRoot(UsesParts $object): int {
    return Tool::secret() + Tool::SECRET + Helper::help() + $object->part;
}

// A namespace that only starts with the same letters: reported.
namespace AcmeExtra;

function otherRoot(): int {
    return \Acme\Lib\Tool::secret();
}

// The global namespace is not a root namespace that it shares with namespaced code: reported.
function globalElement(): int {
    return \AcmeGlobal::inner();
}
