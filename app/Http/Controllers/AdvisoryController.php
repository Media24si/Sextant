<?php

namespace App\Http\Controllers;

use App\Advisories\AdvisoryImporter;
use App\Checks\CheckCouldNotRun;
use App\Http\Requests\AdvisoryRequest;
use App\Models\Advisory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Advisories, on the Minimum versions page (SPEC §11.10, §13.6). Adding,
 * changing or removing one re-runs the checks it concerns (the observer).
 */
class AdvisoryController extends Controller
{
    public function store(AdvisoryRequest $request): RedirectResponse
    {
        $advisory = new Advisory($request->values());
        $advisory->set_by = (int) $request->user()?->id;
        $advisory->save();

        return $this->done("Advisory for {$advisory->targetLabel()} added. {$this->checking($advisory)}");
    }

    public function update(AdvisoryRequest $request, Advisory $advisory): RedirectResponse
    {
        $advisory->fill($request->values());
        $advisory->set_by = (int) $request->user()?->id;
        $advisory->save();

        return $this->done("Advisory for {$advisory->targetLabel()} saved. {$this->checking($advisory)}");
    }

    public function destroy(Advisory $advisory): RedirectResponse
    {
        $advisory->delete();

        return $this->done("Advisory for {$advisory->targetLabel()} removed.");
    }

    /** What a GitHub advisory says, to fill in the form with. Saves nothing. */
    public function import(Request $request, AdvisoryImporter $importer): JsonResponse
    {
        $request->validate(['link' => ['required', 'string', 'max:255']], ['link.required' => 'Paste a GitHub advisory link.']);

        try {
            return response()->json($importer->draft((string) $request->input('link')));
        } catch (CheckCouldNotRun $exception) {
            throw ValidationException::withMessages(['link' => $exception->getMessage()]);
        }
    }

    private function checking(Advisory $advisory): string
    {
        return $advisory->software === null ? 'Repositories are being checked again.' : 'Servers are being checked again.';
    }

    private function done(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }
}
