<?php

declare(strict_types=1);

namespace App\Modules\Imports\Controllers;

use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\View\View;
use App\Modules\Auth\Context\MembershipContext;
use App\Modules\Imports\Services\ImportService;

/** Renders the import wizard shell; everything else goes through ImportsApiController. */
final class ImportsPageController
{
    public function __construct(
        private readonly View $view,
        private readonly ImportService $imports,
    ) {}

    /** @param array<string, string> $params */
    public function index(Request $request, array $params): Response
    {
        $member = $request->attribute('membership');
        if (!$member instanceof MembershipContext) {
            throw new HttpException(403, 'FORBIDDEN', 'You do not have permission to import data.');
        }
        $types = array_values(array_filter(
            ImportService::TYPES,
            fn(string $type): bool => $member->can($this->imports->importer($type)->permission()),
        ));
        if ($types === []) {
            throw new HttpException(403, 'FORBIDDEN', 'You do not have permission to import data.');
        }
        $requested = (string) $request->query('type', '');

        return $this->view->response('imports/index.twig', [
            'membership' => $member,
            'tenant' => $request->attribute('tenant'),
            'types' => $types,
            'selected' => in_array($requested, $types, true) ? $requested : $types[0],
            'can_override' => $member->can('appointments.override_policy'),
        ]);
    }
}
