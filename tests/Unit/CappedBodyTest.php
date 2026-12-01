<?php

use App\Support\Http\CappedBody;

it('keeps only the leading bytes up to the limit', function () {
    $body = new CappedBody(10);

    fwrite($body->resource(), 'hello world, this is long');
    fwrite($body->resource(), 'and more');

    expect($body->contents())->toBe('hello worl');
    expect($body->size())->toBe(10);

    $body->close();
});

it('reports every write as complete so the transfer keeps going', function () {
    $body = new CappedBody(4);

    // cURL aborts a transfer when its write callback reports a short write, so
    // the sink must claim every byte even when it discards them.
    expect(fwrite($body->resource(), str_repeat('a', 8192)))->toBe(8192);
    expect(fwrite($body->resource(), 'tail'))->toBe(4);
    expect($body->contents())->toBe('aaaa');

    $body->close();
});

it('keeps nothing with a zero limit', function () {
    $body = new CappedBody(0);

    fwrite($body->resource(), str_repeat('x', 100_000));

    expect($body->contents())->toBe('');
    expect($body->size())->toBe(0);

    $body->close();
});

it('keeps each sink independent', function () {
    $first = new CappedBody(3);
    $second = new CappedBody(5);

    fwrite($first->resource(), 'abcdef');
    fwrite($second->resource(), 'abcdef');

    expect($first->contents())->toBe('abc');
    expect($second->contents())->toBe('abcde');

    $first->close();
    $second->close();
});

it('can be closed twice', function () {
    $body = new CappedBody(1);

    $body->close();
    $body->close();
})->throwsNoExceptions();
