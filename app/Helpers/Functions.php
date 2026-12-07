<?php

use App\Helpers\ResponseStatusCodes;
use Symfony\Component\HttpFoundation\Response;

if (!function_exists('successResponse')) {
    function successResponse($message = "Successful.", $data = [])
    {
        return response()->json([
            "status" => true,
            "statusCode" => ResponseStatusCodes::OK,
            "message" => $message,
            "data" => $data,
        ], Response::HTTP_OK);
    }
}
//
if (!function_exists('errorResponse')) {
    function errorResponse(int $statusCode = ResponseStatusCodes::BAD_REQUEST, string $message = "An error occurred.", $data = [], $code = Response::HTTP_UNPROCESSABLE_ENTITY)
    {
        return response()->json([
            "status" => false,
            "statusCode" => $statusCode,
            "message" => $message,
            "data" => $data,
        ], $code);
    }
}

if (!function_exists('frontendUrl')) {
    /** Absolute link into the Vue app, for emails and notifications. */
    function frontendUrl(string $path = '/'): string
    {
        $base = rtrim((string) config('app.frontend_url'), '/');
        $host = parse_url($base, PHP_URL_HOST);

        // Non-local deployments (UAT/production) must always emit https:// links in emails.
        if ($host && ! in_array($host, ['localhost', '127.0.0.1'], true) && str_starts_with($base, 'http://')) {
            $base = 'https://' . substr($base, 7);
        }

        return $base . '/' . ltrim($path, '/');
    }
}

if (!function_exists('signedFileUrl')) {
    /** A link to a private file that works without a bearer token and expires after an hour. */
    function signedFileUrl(string $route, $params): string
    {
        $params = is_array($params) ? array_values($params) : [$params];
        $names = [
            'documents.show' => ['document'],
            'bids.evidence' => ['bid'],
            'bids.commitment-file' => ['bid', 'file'],
            'fees.evidence' => ['invoice'],
            'institutions.file' => ['institution', 'index'],
            'tsp.registration.invoice-pdf' => ['invoice'],
            'tsp.registration.receipt-pdf' => ['invoice'],
            'admin.fees.invoice-pdf' => ['invoice'],
            'admin.fees.receipt-pdf' => ['invoice'],
            'investor.bids.invoice-pdf' => ['bid'],
            'investor.bids.receipt-pdf' => ['bid'],
            'bids.invoice-pdf' => ['bid'],
            'bids.receipt-pdf' => ['bid'],
        ];
        $named = array_combine($names[$route], $params);
        $named['uid'] = auth('api')->id();

        return \Illuminate\Support\Facades\URL::temporarySignedRoute($route, now()->addHour(), $named);
    }
}

if (!function_exists('screenPath')) {
    /** The React screen address for a named API route. */
    function screenPath(string $apiUrl): string
    {
        $path = preg_replace('#^https?://[^/]+.*?/api#', '', $apiUrl);
        if ($path === $apiUrl) {
            $parsed = parse_url($apiUrl, PHP_URL_PATH) ?? '/';
            $path = preg_replace('#^.*?/api#', '', $parsed);
        }

        return '/' . ltrim((string) $path, '/');
    }
}

if (! function_exists('titleCase')) {
    /**
     * "Your onboarding request was approved" -> "Your Onboarding Request Was Approved", as the
     * web app's titleCase(): words with inner capitals (e-Offering, QPay, FMDQ, TSP/RM) are kept,
     * small joining words stay lower case unless they come first.
     */
    function titleCase(string $text): string
    {
        $small = ['a', 'an', 'and', 'as', 'at', 'by', 'for', 'in', 'of', 'on', 'or', 'per', 'the', 'to', 'via', 'with', 'from', 'vs'];
        $first = true;

        return (string) preg_replace_callback("/[A-Za-z][A-Za-z'’-]*/u", function ($m) use (&$first, $small) {
            $word = $m[0];
            if (preg_match('/[A-Z]/', substr($word, 1))) {
                $result = $word;
            } elseif (! $first && in_array(strtolower($word), $small, true)) {
                $result = strtolower($word);
            } else {
                $result = ucfirst($word);
            }
            $first = false;

            return $result;
        }, $text);
    }
}
