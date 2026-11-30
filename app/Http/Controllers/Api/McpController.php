<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\McpServerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class McpController extends Controller
{
    /**
     * MCP JSON-RPC endpoint
     *
     * Model Context Protocol server for AI agents. Methods: `initialize`, `ping`, `tools/list`, `tools/call`.
     * Tools and the abilities they need: `list_forms` and `get_form_schema` (`forms:read`), `create_form` (`forms:write`),
     * `submit_form` (`submissions:write`), `list_submissions` (`submissions:read`). A tool call the token lacks the
     * ability for, or that fails, still answers HTTP 200 with `result.isError: true`.
     *
     * @group MCP
     *
     * @authenticated
     *
     * @bodyParam jsonrpc string required Always `2.0`. Example: 2.0
     * @bodyParam id integer required Request id, echoed in the response. Example: 1
     * @bodyParam method string required JSON-RPC method. Example: tools/call
     * @bodyParam params object Method parameters. For `tools/call`: `name` and `arguments`.
     * @bodyParam params.name string Tool name. Example: list_forms
     * @bodyParam params.arguments object Tool arguments.
     * @bodyParam params.arguments.limit integer Example: 20
     *
     * @response 200 scenario="tools/call list_forms" {"jsonrpc":"2.0","id":1,"result":{"content":[{"type":"text","text":"[{\"uuid\":\"9e1a2b3c-4d5e-6f7a-8b9c-0d1e2f3a4b5c\",\"name\":\"Contact\",\"slug\":\"contact-us\",\"type\":\"endpoint\",\"endpoint\":\"https:\/\/forms.example.com\/f\/contact-us\",\"is_encrypted\":false,\"has_webhook\":false,\"created_at\":\"2026-11-30T00:00:00.000000Z\"}]"}]}}
     * @response 200 scenario="tool call missing ability" {"jsonrpc":"2.0","id":1,"result":{"content":[{"type":"text","text":"Error executing tool create_form: Token is missing the 'forms:write' ability."}],"isError":true}}
     * @response 200 scenario="unknown method" {"jsonrpc":"2.0","id":1,"error":{"code":-32601,"message":"Method not found: tools/run"}}
     * @response 401 scenario="unauthenticated" {"message":"Unauthenticated."}
     */
    public function handle(Request $request, McpServerService $mcpService): JsonResponse
    {
        $response = $mcpService->handleMessage($request->all(), $request->user());

        if ($response === null) {
            return response()->json(['jsonrpc' => '2.0', 'result' => null]);
        }

        return response()->json($response);
    }
}
