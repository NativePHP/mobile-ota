<?php

/**
 * applyNow(): install the downloaded payload and restart PHP in place,
 * instead of queueing it for the next launch.
 */

use Illuminate\Support\Facades\Event;
use Native\Mobile\Testing\FakeBridge;
use Native\Mobile\Testing\Native;
use Nativephp\MobileOta\Events\UpdateFailed;
use Nativephp\MobileOta\Ota;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    if (! method_exists(FakeBridge::class, 'macro')) {
        $this->markTestSkipped('This core\'s FakeBridge does not support macros.');
    }

    $this->bridge = Native::fakeBridge();
});

it('asks native to apply now, passing the version it was given', function () {
    Event::fake([UpdateFailed::class]);
    $this->bridge->respondTo('Ota.ApplyNow', ['success' => true, 'version' => 'rel-2', 'restarting' => true]);

    $result = (new Ota)->applyNow('rel-2');

    expect($result['restarting'])->toBeTrue()
        ->and($this->bridge->callsTo('Ota.ApplyNow')[0]['params'])->toBe(['version' => 'rel-2'])
        ->and($this->bridge->callsTo('Ota.Apply'))->toBeEmpty();
    Event::assertNotDispatched(UpdateFailed::class);
});

it('reports a refused apply as a failed update', function () {
    Event::fake([UpdateFailed::class]);
    $this->bridge->respondTo('Ota.ApplyNow', ['success' => false, 'error' => 'no pending payload']);

    $result = (new Ota)->applyNow();

    expect($result)->toBe(['success' => false, 'stage' => 'apply'])
        ->and($this->bridge->callsTo('Ota.ApplyNow')[0]['params'])->toBe([]);
    Event::assertDispatched(UpdateFailed::class);
});
