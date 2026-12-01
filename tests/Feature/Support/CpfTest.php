<?php

use App\Models\User;
use App\Rules\ValidCpf;

it('validates CPF check digits', function (string $cpf, bool $valid) {
    expect(ValidCpf::isValid($cpf))->toBe($valid);
})->with([
    'valid, formatted' => ['529.982.247-25', true],
    'valid, digits only' => ['52998224725', true],
    'wrong first check digit' => ['529.982.247-35', false],
    'wrong second check digit' => ['529.982.247-26', false],
    'repeated digits' => ['111.111.111-11', false],
    'too short' => ['123.456', false],
    'letters' => ['abc.def.ghi-jk', false],
]);

it('normalizes, hashes and masks without exposing the CPF', function () {
    $user = new User;
    $user->setCpf('529.982.247-25');

    expect($user->cpf)->toBe('52998224725')
        ->and($user->cpf_hash)->toBe(User::hashCpf('52998224725'))
        ->and($user->cpf_hash)->not->toContain('52998224725')
        ->and($user->maskedCpf())->toBe('***.982.247-**')
        ->and($user->hasCpf())->toBeTrue();
});

it('clears the CPF and its hash together', function () {
    $user = new User;
    $user->setCpf('529.982.247-25');
    $user->setCpf(null);

    expect($user->cpf)->toBeNull()
        ->and($user->cpf_hash)->toBeNull()
        ->and($user->maskedCpf())->toBeNull()
        ->and($user->hasCpf())->toBeFalse();
});

it('hides CPF fields when the model is serialized', function () {
    $array = User::factory()->withCpf()->make()->toArray();

    expect($array)->not->toHaveKeys(['cpf', 'cpf_hash', 'password']);
});
