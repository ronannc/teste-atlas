<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

// Nenhum teste dispara job de verdade nem chama o provedor: a fila é falsa e qualquer HTTP sem `Http::fake()` falha.
// Os testes de notificação chamam o serviço direto ou conferem o que foi despachado.
pest()->beforeEach(function () {
    Queue::fake();
    Http::preventStrayRequests();
})->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/**
 * Autentica as próximas requisições do teste com um token Sanctum REAL do usuário.
 *
 * O guard guarda o usuário já resolvido; `forgetGuards()` evita que ele "vaze" para a requisição
 * seguinte quando o mesmo teste troca de perfil (ex.: admin e depois cliente).
 */
function actingWithToken(User $user): TestCase
{
    app('auth')->forgetGuards();

    return test()->withToken($user->createToken('test')->plainTextToken);
}
