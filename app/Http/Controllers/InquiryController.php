<?php

namespace App\Http\Controllers;

use App\Models\Inquiry;
use App\Models\Project;
use Illuminate\Http\Request;

class InquiryController
{
    public function index(Request $request, Project $project)
    {
        $this->authorizeProject($request, $project);
        $inquiries = $project->inquiries()->latest()->paginate(20);

        return view('inquiries', compact('project', 'inquiries'));
    }

    public function markRead(Request $request, Project $project, Inquiry $inquiry)
    {
        $this->authorizeInquiry($request, $project, $inquiry);
        $inquiry->update(['read_at' => now()]);

        return back()->with('notice', 'Inquiry marked as read.');
    }

    public function destroy(Request $request, Project $project, Inquiry $inquiry)
    {
        $this->authorizeInquiry($request, $project, $inquiry);
        $inquiry->delete();

        return back()->with('notice', 'Inquiry deleted.');
    }

    private function authorizeProject(Request $request, Project $project): void
    {
        abort_unless((int) $project->user_id === (int) $request->user()->id, 404);
    }

    private function authorizeInquiry(Request $request, Project $project, Inquiry $inquiry): void
    {
        $this->authorizeProject($request, $project);
        abort_unless((int) $inquiry->project_id === (int) $project->id, 404);
    }
}
