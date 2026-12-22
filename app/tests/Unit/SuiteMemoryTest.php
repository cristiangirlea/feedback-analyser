<?php

/*
 * Each test boots an application that lives in reference cycles. Unless the next test's set-up
 * collects them, hundreds of finished applications wait for PHP's own collector, and the whole
 * suite outgrows the default memory limit though every test passes alone.
 */

final class FinishedApplication
{
    public static ?WeakReference $held = null;
}

it('keeps a weak reference to its application for the test after it', function () {
    FinishedApplication::$held = WeakReference::create(app());

    expect(FinishedApplication::$held->get())->toBe(app());
});

it('finds the application of the test before it freed by its own set-up', function () {
    expect(FinishedApplication::$held)->toBeInstanceOf(WeakReference::class)
        ->and(FinishedApplication::$held->get())->toBeNull();
})->depends('it keeps a weak reference to its application for the test after it');
