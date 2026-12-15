<?php

use App\Support\PhoneNumber;

it('normalizes Philippine mobile numbers to one form', function (string $input) {
    expect(PhoneNumber::normalize($input))->toBe('09171234567');
})->with(['0917-123-4567', '+63 917 123 4567', '639171234567', '917 123 4567', '(0917) 123 4567']);

it('keeps digits only for other numbers', function () {
    expect(PhoneNumber::normalize('(02) 8123-4567'))->toBe('0281234567');
});
