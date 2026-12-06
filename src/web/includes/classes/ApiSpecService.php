<?php
/**
 * Downloadable descriptions of the RESTful API: an OpenAPI 3 document and a
 * Postman v2.1 collection, both pointed at this site. Neither carries a key.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class ApiSpecService
{
    public const VERSION = '1.0.0';

    public static function baseUrl(): string
    {
        return NotificationService::baseUrl() . '/api/v1';
    }

    /**
     * @return array<string, mixed>
     */
    public static function openApi(): array
    {
        $site  = (string) Settings::get('app_name', 'LMS');
        $query = [
            self::param('certificate', 'Certificate number, exact match (case-insensitive).', 'LMS-2025-40F0FD70AF'),
            self::param('email', 'Learner email address, exact match (login or personal email).', 'learner@example.com'),
            self::param('first_name', 'Learner first name. Must be sent with last_name.', 'Jane'),
            self::param('last_name', 'Learner last name. Must be sent with first_name.', 'Doe'),
        ];
        $responses = [
            '200' => ['description' => 'Lookup ran. "valid" is true when at least one matching certificate is currently valid. No match returns count 0, not 404.',
                      'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/LookupResponse']]]],
            '400' => self::errorResponse('Missing or malformed search criteria.'),
            '401' => self::errorResponse('Missing, unknown, or revoked API key.'),
            '405' => self::errorResponse('Method not allowed.'),
            '429' => self::errorResponse('Rate limit reached, or too many failed keys from this address. See Retry-After.'),
        ];

        return [
            'openapi' => '3.0.3',
            'info'    => [
                'title'       => $site . ' Certificate Validation API',
                'version'     => self::VERSION,
                'description' => "Look up and validate certificates issued by {$site}, for CPE bodies and other services.\n\n"
                    . "Search by certificate number, email address, or first and last name. Matches are exact and "
                    . "case-insensitive; criteria combine with AND. POST keeps personal data out of URLs and logs, "
                    . "so prefer it over GET with query parameters.",
            ],
            'servers'  => [['url' => self::baseUrl()]],
            'security' => [['bearerAuth' => []], ['apiKeyHeader' => []]],
            'paths'    => [
                '/certificates' => [
                    'get' => [
                        'summary'     => 'Search certificates (query string)',
                        'operationId' => 'searchCertificates',
                        'parameters'  => $query,
                        'responses'   => $responses,
                    ],
                    'post' => [
                        'summary'     => 'Search certificates (request body)',
                        'operationId' => 'searchCertificatesPost',
                        'requestBody' => [
                            'required' => true,
                            'content'  => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/LookupRequest']]],
                        ],
                        'responses' => $responses,
                    ],
                ],
                '/certificates/{certificate_number}' => [
                    'get' => [
                        'summary'     => 'Validate one certificate by number',
                        'operationId' => 'getCertificate',
                        'parameters'  => [[
                            'name' => 'certificate_number', 'in' => 'path', 'required' => true,
                            'schema' => ['type' => 'string', 'example' => 'LMS-2025-40F0FD70AF'],
                        ]],
                        'responses' => $responses,
                    ],
                ],
                '/courses/{course_id}' => [
                    'get' => [
                        'summary'     => 'Public facts about one certificate-issuing course',
                        'description' => 'course_id is the course.id a certificate lookup returns. Answers only for courses that issue certificates.',
                        'operationId' => 'getCourse',
                        'parameters'  => [[
                            'name' => 'course_id', 'in' => 'path', 'required' => true,
                            'schema' => ['type' => 'string', 'pattern' => '^[0-9a-f]{32}$'],
                        ]],
                        'responses' => [
                            '200' => ['description' => 'The course', 'content' => ['application/json' => ['schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'ok'     => ['type' => 'boolean'],
                                    'course' => ['type' => 'object', 'properties' => [
                                        'id'           => ['type' => 'string'],
                                        'title'        => ['type' => 'string'],
                                        'summary'      => ['type' => 'string', 'nullable' => true],
                                        'credit_hours' => ['type' => 'number', 'nullable' => true],
                                    ]],
                                ],
                            ]]]],
                            '401' => $responses['401'],
                            '404' => self::errorResponse('No certificate-issuing course has that id.'),
                            '429' => $responses['429'],
                        ],
                    ],
                ],
            ],
            'components' => [
                'securitySchemes' => [
                    'bearerAuth'   => ['type' => 'http', 'scheme' => 'bearer', 'description' => 'API key from Admin > RESTful API.'],
                    'apiKeyHeader' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-API-Key'],
                ],
                'schemas' => self::schemas(),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function postman(): array
    {
        $site = (string) Settings::get('app_name', 'LMS');
        $get = static fn (string $name, string $query, string $path = '/certificates') => [
            'name'    => $name,
            'request' => [
                'method' => 'GET',
                'header' => [],
                'url'    => '{{base_url}}' . $path . $query,
            ],
        ];

        return [
            'info' => [
                'name'        => $site . ' Certificate Validation API',
                'description' => 'Set the api_key collection variable to a key from Admin > RESTful API.',
                'schema'      => 'https://schema.getpostman.com/json/collection/v2.1.0/collection.json',
            ],
            'auth' => [
                'type'   => 'bearer',
                'bearer' => [['key' => 'token', 'value' => '{{api_key}}', 'type' => 'string']],
            ],
            'variable' => [
                ['key' => 'base_url', 'value' => self::baseUrl()],
                ['key' => 'api_key', 'value' => ''],
            ],
            'item' => [
                [
                    'name'    => 'Validate by certificate number',
                    'request' => [
                        'method' => 'GET',
                        'header' => [],
                        'url'    => '{{base_url}}/certificates/LMS-2025-40F0FD70AF',
                    ],
                ],
                $get('Search by email (GET)', '?email=learner@example.com'),
                $get('Search by name (GET)', '?first_name=Jane&last_name=Doe'),
                [
                    'name'    => 'Search (POST, keeps personal data out of URLs)',
                    'request' => [
                        'method' => 'POST',
                        'header' => [['key' => 'Content-Type', 'value' => 'application/json']],
                        'body'   => [
                            'mode' => 'raw',
                            'raw'  => json_encode(['first_name' => 'Jane', 'last_name' => 'Doe', 'email' => 'learner@example.com'], JSON_PRETTY_PRINT),
                        ],
                        'url' => '{{base_url}}/certificates',
                    ],
                ],
                $get('Course details (for badges)', '', '/courses/8e09034afcde8ab12ca677a112846332'),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function param(string $name, string $desc, string $example): array
    {
        return ['name' => $name, 'in' => 'query', 'required' => false, 'description' => $desc,
                'schema' => ['type' => 'string', 'example' => $example]];
    }

    /**
     * @return array<string, mixed>
     */
    private static function errorResponse(string $desc): array
    {
        return ['description' => $desc,
                'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Error']]]];
    }

    /**
     * @return array<string, mixed>
     */
    private static function schemas(): array
    {
        $num  = ['type' => 'number', 'nullable' => true];
        $str  = ['type' => 'string', 'nullable' => true];
        return [
            'LookupRequest' => [
                'type' => 'object',
                'description' => 'At least one of certificate, email, or first_name with last_name.',
                'properties' => [
                    'certificate' => ['type' => 'string'],
                    'email'       => ['type' => 'string', 'format' => 'email'],
                    'first_name'  => ['type' => 'string'],
                    'last_name'   => ['type' => 'string'],
                ],
            ],
            'LookupResponse' => [
                'type' => 'object',
                'properties' => [
                    'ok'          => ['type' => 'boolean'],
                    'valid'       => ['type' => 'boolean', 'description' => 'True when at least one result is a currently valid certificate.'],
                    'count'       => ['type' => 'integer'],
                    'valid_count' => ['type' => 'integer'],
                    'results'     => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Certificate']],
                ],
            ],
            'Certificate' => [
                'type' => 'object',
                'properties' => [
                    'certificate_number' => ['type' => 'string', 'example' => 'LMS-2025-40F0FD70AF'],
                    'valid'          => ['type' => 'boolean'],
                    'status'         => ['type' => 'string', 'enum' => ['valid', 'invalid']],
                    'invalid_reason' => ['type' => 'string', 'nullable' => true, 'enum' => [
                        'course_deleted', 'course_no_longer_issues_certificates', 'course_incomplete', 'assessments_not_passed', null,
                    ]],
                    'issued_at' => ['type' => 'string', 'format' => 'date-time', 'description' => 'UTC.'],
                    'issued_on' => ['type' => 'string', 'format' => 'date', 'description' => 'Date in the school\'s time zone, as printed.'],
                    'student'   => ['type' => 'object', 'properties' => [
                        'name'       => ['type' => 'string', 'description' => 'Name as printed on the certificate.'],
                        'first_name' => $str,
                        'last_name'  => $str,
                        'email'      => ['type' => 'string'],
                    ]],
                    'course' => ['type' => 'object', 'properties' => [
                        'id'           => ['type' => 'string'],
                        'title'        => ['type' => 'string'],
                        'credit_hours' => $num + ['description' => 'Credit (CPE) hours the course awards.'],
                    ]],
                    'grade' => ['type' => 'object', 'properties' => [
                        'percent'     => $num + ['description' => 'Average grade: the mean of the percentage on each graded assessment, best attempt each.'],
                        'score'       => ['type' => 'number'],
                        'max_score'   => ['type' => 'number'],
                        'assessments' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                            'title'     => ['type' => 'string'],
                            'type'      => ['type' => 'string', 'enum' => ['quiz', 'exam', 'assignment']],
                            'score'     => $num,
                            'max_score' => $num,
                            'percent'   => $num,
                            'passed'    => ['type' => 'boolean'],
                        ]]],
                    ]],
                ],
            ],
            'Error' => [
                'type' => 'object',
                'properties' => [
                    'ok'    => ['type' => 'boolean', 'example' => false],
                    'error' => ['type' => 'object', 'properties' => [
                        'code'    => ['type' => 'string'],
                        'message' => ['type' => 'string'],
                    ]],
                ],
            ],
        ];
    }
}
