<?php

namespace Tests\Concerns;

use App\Models\ClientCompany;
use App\Models\ClientRequest;
use App\Models\User;
use App\Models\Workspace;
use App\Support\AgentApi\AgentApiVersion;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The client request operations as the request pages call them: on the
 * signed-in session, at /api/v1, with an Idempotency-Key on every write.
 */
trait CallsRequestApi
{
    /**
     * @param  array<string, mixed>  $body
     * @return TestResponse<Response>
     */
    protected function requestApi(User $user, string $method, string $url, array $body = [], ?string $key = null): TestResponse
    {
        $headers = $method === 'GET' ? [] : ['Idempotency-Key' => $key ?? (string) Str::uuid()];

        // The cookie's value is irrelevant: the test guard holds the user. It makes the call a browser's.
        $this->actingAs($user, 'web')->withCredentials()->withUnencryptedCookie((string) config('session.cookie'), Str::random(40));
        if ($method === 'GET' || $body !== []) {
            return $this->json($method, $url, $body, $headers);
        }

        // A write with nothing to say sends `{}`, as the browser's client does: an empty PHP array would go out as `[]`.
        return $this->call($method, $url, [], $this->prepareCookiesForJsonRequest(), [], $this->transformHeadersToServerVars($headers + [
            'CONTENT_LENGTH' => '2', 'CONTENT_TYPE' => 'application/json', 'Accept' => 'application/json',
        ]), '{}');
    }

    /** A request operation's URL: `''`, `/comments`, `/transition`, `/files/download-urls`, `/uploads`... */
    protected function requestApiUrl(Workspace $workspace, ClientRequest|string $request, string $suffix = '', ?string $side = null): string
    {
        $id = $request instanceof ClientRequest ? $request->public_id : $request;

        return '/api/v1/workspaces/'.$workspace->public_id.'/requests/'.$id.$suffix.($side === null ? '' : '?side='.$side);
    }

    protected function requestCreateUrl(Workspace $workspace, ClientCompany $company, ?string $side = null): string
    {
        return '/api/v1/workspaces/'.$workspace->public_id.'/clients/'.$company->public_id.'/requests'.($side === null ? '' : '?side='.$side);
    }

    /** The opaque version the API hands out for the request as it now stands. */
    protected function requestVersion(ClientRequest $request): string
    {
        return AgentApiVersion::for($request->refresh());
    }
}
