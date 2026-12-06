<?php

// Un-namespaced code of the project: not reported, the global namespace is the namespace of the element.
// (Not because of a shared root namespace: the global namespace has none.)
function useAcmeGlobal(): int {
    return AcmeGlobal::inner();
}
