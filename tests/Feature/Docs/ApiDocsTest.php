<?php

use Illuminate\Support\Facades\Gate;

beforeEach(function () {
    // Fora do ambiente local o Scramble restringe a tela; o teste libera o acesso.
    Gate::define('viewApiDocs', fn ($user = null) => true);
});

it('serves the interactive documentation page', function () {
    $this->get('/docs/api')->assertOk();
});

it('documents the auth endpoints, with Bearer only on the protected ones', function () {
    $spec = $this->getJson('/docs/api.json')->assertOk()->json();

    expect($spec['info']['title'])->toBe('Atlas Tickets API')
        ->and($spec['paths'])->toHaveKeys(['/v1/auth/register', '/v1/auth/login', '/v1/auth/logout', '/v1/me'])
        ->and($spec['paths']['/v1/auth/register']['post']['security'])->toBe([])
        ->and($spec['paths']['/v1/auth/login']['post']['security'])->toBe([])
        ->and($spec['paths']['/v1/auth/logout']['post'])->not->toHaveKey('security')
        ->and($spec['paths']['/v1/me']['get'])->not->toHaveKey('security')
        ->and($spec['security'])->toBe([['http' => []]]);
});

it('documents the organizer and customer endpoints, all protected by Bearer', function () {
    $spec = $this->getJson('/docs/api.json')->assertOk()->json();

    expect($spec['paths'])->toHaveKeys([
        '/v1/organizers', '/v1/organizers/{organizer}', '/v1/customers', '/v1/customers/{customer}',
    ])
        ->and($spec['paths']['/v1/organizers'])->toHaveKeys(['get', 'post'])
        ->and($spec['paths']['/v1/organizers/{organizer}'])->toHaveKeys(['get', 'patch', 'delete'])
        ->and($spec['paths']['/v1/customers'])->toHaveKey('get')->not->toHaveKey('post')
        ->and($spec['paths']['/v1/customers/{customer}'])->toHaveKeys(['get', 'patch', 'delete'])
        ->and($spec['paths']['/v1/organizers']['get'])->not->toHaveKey('security');
});

it('documents the event, sector and seat endpoints', function () {
    $spec = $this->getJson('/docs/api.json')->assertOk()->json();

    expect($spec['paths'])->toHaveKeys([
        '/v1/events', '/v1/events/{event}', '/v1/events/{event}/sectors',
        '/v1/events/{event}/sectors/{sector}', '/v1/events/{event}/seats',
    ])
        ->and($spec['paths']['/v1/events'])->toHaveKeys(['get', 'post'])
        ->and($spec['paths']['/v1/events/{event}'])->toHaveKeys(['get', 'patch', 'delete'])
        ->and($spec['paths']['/v1/events/{event}/sectors'])->toHaveKeys(['get', 'post'])
        ->and($spec['paths']['/v1/events/{event}/sectors/{sector}'])->toHaveKeys(['get', 'patch', 'delete'])
        ->and($spec['paths']['/v1/events/{event}/seats'])->toHaveKey('get')
        ->and($spec['paths']['/v1/events/{event}/seats']['get'])->not->toHaveKey('security');
});

it('hides the documentation outside the allowed environments', function () {
    Gate::define('viewApiDocs', fn ($user = null) => false);

    $this->get('/docs/api')->assertForbidden();
});

it('documents the reservation, ticket and webhook endpoints, the webhook with its own token scheme', function () {
    $spec = $this->getJson('/docs/api.json')->assertOk()->json();

    expect($spec['paths'])->toHaveKeys([
        '/v1/events/{event}/reservations', '/v1/reservations', '/v1/reservations/{reservation}',
        '/v1/tickets', '/v1/tickets/{ticket}', '/v1/tickets/{ticket}/qr',
        '/v1/webhooks/reservations/{reservation}/confirm',
    ])
        ->and($spec['paths']['/v1/events/{event}/reservations'])->toHaveKey('post')
        ->and($spec['paths']['/v1/reservations']['get'])->not->toHaveKey('security')
        ->and($spec['paths']['/v1/webhooks/reservations/{reservation}/confirm']['post']['security'])->toBe([['webhookToken' => []]])
        ->and($spec['components']['securitySchemes'])->toHaveKey('webhookToken');
});
