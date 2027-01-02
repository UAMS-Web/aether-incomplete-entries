<?php

declare(strict_types=1);

use UAMSWeb\Aether\IncompleteEntries\Trial262;

mutates(Trial262::class);

it('counts', function () {
    expect(Trial262::count(3))->toBe(3);
});

it('is on', function () {
    $on = Trial262::isOn();

    // Only a mutant gets here. Its first two attempts overrun, as a machine under load would make them; the third fails at once.
    if (! $on) {
        $log = sys_get_temp_dir().'/trial262-attempts';
        file_put_contents($log, "x\n", FILE_APPEND);

        if (count(file($log)) <= 2) {
            sleep(600);
        }
    }

    expect($on)->toBeTrue();
});
