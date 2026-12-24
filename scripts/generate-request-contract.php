#!/usr/bin/env php
<?php

/**
 * Regenerate the code-owned client request components, the team's, the client's
 * and the subcontractor's, then the full operation
 * document. The components go in first because the operation catalog reads them
 * from the checked document while it builds.
 */
use App\Services\AgentApi\Operations\ClientRequestOperations;
use App\Services\AgentApi\Operations\SharedRequestOperations;
use App\Support\AgentApi\AgentApiResponseSchemaCatalog;
use App\Support\AgentApi\AgentOpenApi;
use Bherila\McpLaravelBridge\OpenApi\OpenApiDocumentBuilder;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../vendor/autoload.php';
$path = __DIR__.'/../public/openapi/svc-agent-v1.json';
// Decoded as objects, so the document's empty schema maps ({}) stay maps on the way through.
$document = json_decode((string) file_get_contents($path), false, flags: JSON_THROW_ON_ERROR);
foreach (ClientRequestOperations::components() as $component) {
    $document->components->schemas->{$component} = json_decode(json_encode(ClientRequestOperations::schema($component), JSON_THROW_ON_ERROR), false, flags: JSON_THROW_ON_ERROR);
}
foreach (SharedRequestOperations::components() as $component) {
    $document->components->schemas->{$component} = json_decode(json_encode(SharedRequestOperations::schema($component), JSON_THROW_ON_ERROR), false, flags: JSON_THROW_ON_ERROR);
}
file_put_contents($path, json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
AgentApiResponseSchemaCatalog::flush();
OpenApiDocumentBuilder::write(AgentOpenApi::checked()->full(), $path);
echo "Client request components and OpenAPI regenerated.\n";
