<?php

namespace App\Http\Controllers\Compliance;

use App\Compliance\ComplianceAccess;
use App\Compliance\ComplianceExport;
use App\Compliance\ComplianceRequests;
use App\Http\Controllers\Controller;
use App\Models\Entity;
use App\Models\Person;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * A company's Compliance tab: ask a person for missing documents, download
 * the pack. The tab's data comes with the company page (EntityController).
 */
class ComplianceController extends Controller
{
    public function request(Request $request, Entity $entity, ComplianceRequests $requests): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless(ComplianceAccess::canManageCompany($user, $entity), 403);

        $data = $request->validate(['person_id' => ['required', 'integer']]);
        $person = Person::query()->whereKey((int) $data['person_id'])->firstOrFail();
        $requests->send($user, $entity, $person);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Request sent to :name.', ['name' => $person->displayName()])]);

        return back();
    }

    /** A plain form post (not Inertia): the browser downloads the ZIP. */
    public function export(Request $request, Entity $entity, ComplianceExport $export): BinaryFileResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless(ComplianceAccess::canViewCompany($user, $entity), 403);

        $data = $request->validate([
            'password' => ['nullable', 'string', 'min:12', 'max:128'],
        ]);
        $password = isset($data['password']) && $data['password'] !== '' ? $data['password'] : null;

        $path = $export->build($user, $entity, $password);
        // Gone after sending, also when the client disconnects or the worker
        // dies mid-send (and the hourly sweep catches anything left).
        register_shutdown_function(fn () => is_file($path) && @unlink($path));
        $name = 'compliance-'.Str::slug($entity->code ?: $entity->name).'-'.now()->toDateString().'.zip';

        return response()->download($path, $name, [
            'Content-Type' => 'application/zip',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ])->deleteFileAfterSend();
    }
}
