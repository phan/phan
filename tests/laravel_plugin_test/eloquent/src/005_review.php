<?php

use App\Models\Account;
use App\Models\Invoice;
use App\Models\KnownScope;
use App\Models\Magic;
use App\Models\Report;
use App\Models\Shirt;
use App\Models\Ticket;
use App\Models\Tree;
use App\Models\UnknownScope;

/**
 * Cases of the first review of the Eloquent support
 */
function review(Magic $magic, Invoice $invoice, KnownScope|UnknownScope $either, Account $account, ?\DateTime $maybe_date, ?array $maybe_array): void
{
    // Recursive scopes: unknown (and no endless inspection)
    $depth = Tree::depth(3);                         '@phan-debug-var $depth';
    $ping = Tree::ping(3);                           '@phan-debug-var $ping';
    $pong = Tree::query()->pong(3);                  '@phan-debug-var $pong';
    $through_model = Tree::throughModel(3);          '@phan-debug-var $through_model';

    // A model, a base model or a builder that overrides __call()/__callStatic(): not forwarded (unknown, not reported)
    $magic_static = Magic::where('a', 1);            '@phan-debug-var $magic_static';
    $magic_instance = $magic->where('a', 1);         '@phan-debug-var $magic_instance';
    $invoice_static = Invoice::where('a', 1);        '@phan-debug-var $invoice_static';
    $invoice_instance = $invoice->where('a', 1);     '@phan-debug-var $invoice_instance';
    $ticket_scope = Ticket::open();                  '@phan-debug-var $ticket_scope';
    // ... but a real method of that builder is still that method
    $ticket_where = Ticket::where('a', 1);           '@phan-debug-var $ticket_where';

    // A scope with the name of a method of the base query builder is the scope, also on a builder
    $limit = Shirt::limit('small');                  '@phan-debug-var $limit';
    $limit_query = Shirt::query()->limit('small');   '@phan-debug-var $limit_query';
    // The method with the Scope attribute wins over scopeColor()
    Shirt::color('red');
    Shirt::query()->color('red');

    // Scopes that may change their builder parameter: unknown
    $ids = Report::ids();                            '@phan-debug-var $ids';
    $destructured = Report::destructured();          '@phan-debug-var $destructured';
    $captured = Report::capturedByReference();       '@phan-debug-var $captured';
    $by_reference = Report::byReferenceHelper();     '@phan-debug-var $by_reference';
    $by_value = Report::byValueHelper();             '@phan-debug-var $by_value';

    // A union where the result is known for one class only: unknown
    $mark = $either->mark();                         '@phan-debug-var $mark';

    // A nullable date to a date attribute is stored
    $account->published_at = $maybe_date;
    // Still reported: a nullable array to a column without a cast
    $account->count = $maybe_array;
    // Still reported: the argument types of a scope (here the attributed color(string))
    Shirt::color(42);
}
