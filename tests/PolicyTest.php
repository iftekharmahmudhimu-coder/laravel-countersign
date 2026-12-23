<?php

declare(strict_types=1);

use Countersign\Exceptions\UnreadableArgument;
use Countersign\ProposedAction;
use Countersign\Requirement;
use Countersign\Support\Canonical;
use Countersign\Support\VisibleText;

it('reads numbers strictly', function (): void {
    $read = fn (mixed $value): int|float => (new ProposedAction('t', ['n' => $value]))->number('n');

    expect($read(5))->toBe(5)->and($read('5'))->toBe(5)->and($read('-5.5'))->toBe(-5.5);

    foreach (['50,000', '1e9', ' 5', "5\n", '', '0x1A', null, true, [], INF, NAN] as $bad) {
        expect(fn () => $read($bad))->toThrow(UnreadableArgument::class);
    }
});

it('rejects requirements that could never protect anything', function (Closure $make): void {
    expect($make)->toThrow(InvalidArgumentException::class);
})->with([
    [fn () => Requirement::signedBy('x', 0)],
    [fn () => Requirement::signedBy(' ')],
    [fn () => Requirement::signedBy('x')->expiresAfter(0)],
    [fn () => Requirement::signedBy('x')->escalateAfter(5, '')],
]);

it('is immutable', function (): void {
    $base = Requirement::signedBy('x');
    $base->thenSignedBy('y')->because('z');

    expect($base->stages)->toHaveCount(1)->and($base->reason)->toBeNull();
});

it('hashes equal data equally and different data differently', function (): void {
    expect(Canonical::json(['b' => 1, 'a' => ['d' => 1, 'c' => 500.0]]))->toBe(Canonical::json(['a' => ['c' => 500, 'd' => 1], 'b' => 1]))
        ->and(Canonical::json(['a' => [1, 2]]))->not->toBe(Canonical::json(['a' => [2, 1]]))
        ->and(Canonical::json(['a' => '5']))->not->toBe(Canonical::json(['a' => 5]));
});

it('keeps normal text intact while exposing hidden characters', function (): void {
    expect(VisibleText::of("রিফান্ড ৳৫০০\nনিশ্চিত"))->toBe("রিফান্ড ৳৫০০\nনিশ্চিত")
        ->and(VisibleText::of("pay\u{200B}pal \u{202E}x\u{0007}"))->toBe('pay[U+200B]pal [U+202E]x[U+0007]')
        ->and(VisibleText::of(['a' => true]))->toBe("{\n    \"a\": true\n}")
        ->and(VisibleText::of("\xFF"))->toBeString();
});
