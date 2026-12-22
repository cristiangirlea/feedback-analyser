<?php

/*
 * Each test boots an application that lives in reference cycles. Unless the next test's set-up
 * collects them, hundreds of finished applications wait for PHP's own collector, and the whole
 * suite outgrows the default memory limit though every test passes alone.
 */

final class FinishedApplication
{
    public static ?WeakReference $held = null;

    // Whether PHP's own collector was on before the first test turned it off; null once it is restored.
    public static ?bool $collecting = null;

    public static function restoreCollector(): void
    {
        if (self::$collecting === true) {
            gc_enable();
        }

        self::$collecting = null;
    }
}

// A filtered or failing run must not leave PHP's own collector off for the tests after this file.
afterAll(fn () => FinishedApplication::restoreCollector());

it('keeps a weak reference to its application for the test after it', function () {
    // Off until the next test has looked, so only its set-up can free this application.
    FinishedApplication::$collecting = gc_enabled();
    gc_disable();
    FinishedApplication::$held = WeakReference::create(app());

    expect(FinishedApplication::$held->get())->toBe(app());
});

it('finds the application of the test before it freed by its own set-up', function () {
    try {
        expect(FinishedApplication::$collecting)->not->toBeNull()
            ->and(gc_enabled())->toBeFalse()
            ->and(FinishedApplication::$held)->toBeInstanceOf(WeakReference::class)
            ->and(FinishedApplication::$held->get())->toBeNull();
    } finally {
        FinishedApplication::restoreCollector();
    }
})->depends('it keeps a weak reference to its application for the test after it');
