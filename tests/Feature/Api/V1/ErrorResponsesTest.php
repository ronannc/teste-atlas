<?php

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->admin = User::factory()->admin()->create();
    $this->customer = User::factory()->customer()->create();
});

it('runs in Brazilian Portuguese', function () {
    expect(app()->getLocale())->toBe('pt_BR')
        ->and(config('app.fallback_locale'))->toBe('en');
});

it('answers 401 in Portuguese with only a message', function () {
    $this->getJson('/api/v1/me')
        ->assertUnauthorized()
        ->assertExactJson(['message' => 'Não autenticado.']);
});

it('answers 403 in Portuguese, without internals', function () {
    actingWithToken($this->customer)->getJson('/api/v1/organizers')
        ->assertForbidden()
        ->assertExactJson(['message' => 'Você não tem permissão para realizar esta ação.']);
});

it('answers 403 in Portuguese when a controller authorizes, not only a form request', function () {
    $organizer = User::factory()->organizer()->create();

    actingWithToken($this->customer)->getJson("/api/v1/organizers/{$organizer->id}")
        ->assertForbidden()
        ->assertExactJson(['message' => 'Você não tem permissão para realizar esta ação.']);
});

it('answers 404 for a missing record without leaking the model class or a stack trace', function () {
    $response = actingWithToken($this->admin)->getJson('/api/v1/organizers/999999')
        ->assertNotFound()
        ->assertExactJson(['message' => 'Recurso não encontrado.']);

    expect($response->getContent())->not->toContain('App\\\\Models')->not->toContain('trace');
});

it('answers 404 for an unknown API route in Portuguese', function () {
    actingWithToken($this->admin)->getJson('/api/v1/nao-existe')
        ->assertNotFound()
        ->assertExactJson(['message' => 'Rota não encontrada.']);
});

it('answers 405 in Portuguese keeping the Allow header', function () {
    $response = actingWithToken($this->admin)->putJson('/api/v1/organizers/1')
        ->assertStatus(405)
        ->assertExactJson(['message' => 'Método não permitido para esta rota.']);

    expect($response->headers->get('Allow'))->toContain('PATCH');
});

it('answers 429 in Portuguese keeping Retry-After', function () {
    foreach (range(1, 10) as $attempt) {
        $this->postJson('/api/v1/auth/register', ['email' => 'invalido'])->assertUnprocessable();
    }

    $response = $this->postJson('/api/v1/auth/register', ['email' => 'invalido'])
        ->assertTooManyRequests()
        ->assertExactJson(['message' => 'Muitas tentativas. Tente novamente em instantes.']);

    expect($response->headers->has('Retry-After'))->toBeTrue();
});

it('translates validation messages and field names', function () {
    $response = $this->postJson('/api/v1/auth/register', [
        'email' => 'nao-e-email',
        'password' => 'curta',
        'password_confirmation' => 'diferente',
        'cpf' => '111.111.111-11',
    ])->assertUnprocessable();

    expect($response->json('errors.name.0'))->toBe('O campo nome é obrigatório.')
        ->and($response->json('errors.email.0'))->toBe('O campo e-mail deve ser um endereço de e-mail válido.')
        ->and($response->json('errors.password'))->toContain(
            'A confirmação do campo senha não confere.',
            'O campo senha deve ter pelo menos 8 caracteres.',
        )
        ->and($response->json('errors.cpf.0'))->toBe('O campo CPF não é um CPF válido.');
});

it('translates the unique rule, the business rules and the login failure', function () {
    User::factory()->create(['email' => 'maria@example.com']);

    $this->postJson('/api/v1/auth/register', [
        'name' => 'Maria', 'email' => 'maria@example.com',
        'password' => 'senha-segura-1', 'password_confirmation' => 'senha-segura-1',
    ])->assertUnprocessable()->assertJsonPath('errors.email.0', 'O valor informado para e-mail já está em uso.');

    $this->postJson('/api/v1/auth/login', ['email' => 'ninguem@example.com', 'password' => 'qualquer-1'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.email.0', 'E-mail ou senha inválidos.');
});

it('translates the pagination labels', function () {
    User::factory()->organizer()->count(2)->create();

    $labels = actingWithToken($this->admin)->getJson('/api/v1/organizers?per_page=1')->json('meta.links.*.label');

    expect($labels)->toContain('&laquo; Anterior', 'Próxima &raquo;');
});

it('leaves non-API routes with the default handling', function () {
    $response = $this->get('/pagina-web-que-nao-existe')->assertNotFound();

    expect($response->getContent())->not->toContain('Rota não encontrada.');
});
