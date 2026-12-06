<?php

namespace App\Http\Controllers;

use App\Models\Project;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PublicInquiryController
{
    public function store(Request $request, string $slug): RedirectResponse
    {
        $project = Project::where('slug', $slug)->where('status', 'published')->firstOrFail();
        abort_unless(data_get($project->site_data, 'inquiry_form_enabled', false), 404);

        $serviceNames = collect(data_get($project->site_data, 'services', []))
            ->map(fn ($service) => is_array($service) ? ($service['name'] ?? null) : $service)
            ->filter(fn ($name) => is_string($name) && $name !== '')
            ->values()->all();

        $data = $request->validate([
            'customer_name' => 'required|string|max:120',
            'email' => 'required|email:rfc|max:190',
            'phone' => 'nullable|string|max:50',
            'service' => ['nullable', 'string', 'max:160', Rule::in($serviceNames)],
            'message' => 'required|string|min:10|max:4000',
            'company_website' => 'nullable|string|max:255',
        ]);

        if (filled($data['company_website'] ?? null)) {
            return back()->with('inquiry_notice', 'Thank you. Your message has been received.')->withFragment('contact');
        }

        $project->inquiries()->create(collect($data)->except('company_website')->all());

        return back()->with('inquiry_notice', 'Thank you. Your message has been sent to the business.')->withFragment('contact');
    }
}
