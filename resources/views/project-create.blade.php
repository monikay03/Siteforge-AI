@extends('layout')
@section('title', 'New business profile')
@section('content')
<a href="{{ route('dashboard') }}" class="text-sm font-semibold text-teal">← Back to dashboard</a>
<div class="mt-4 max-w-4xl">
    <p class="text-sm font-semibold uppercase tracking-[.16em] text-teal">Business information</p>
    <h1 class="mt-2 text-3xl font-bold text-navy">Tell us what you already know</h1>
    <p class="mt-2 text-slate-500">Add any details you have. The business category guides the website design. You can fill gaps later.</p>
</div>
<form method="post" action="{{ route('projects.store') }}" enctype="multipart/form-data" class="mt-7 space-y-6">
    @csrf
    <section class="panel p-6 sm:p-8">
        <div class="mb-5"><h2 class="text-lg font-bold text-navy">Business profile</h2><p class="mt-1 text-sm text-slate-500">Only information you provide is saved as business information.</p></div>
        <div class="grid gap-5 sm:grid-cols-2">
            <label class="block text-sm font-semibold">Business name <span class="text-rose-600">*</span><input class="field mt-2" name="business_name" maxlength="160" value="{{ old('business_name') }}" required></label>
            <label class="block text-sm font-semibold">Business category<select class="field mt-2" name="business_category" required><option value="local_business">Local business</option><option value="beauty" @selected(old('business_category')==='beauty')>Beauty and creative services</option><option value="restaurant" @selected(old('business_category')==='restaurant')>Restaurant or cafe</option><option value="portfolio" @selected(old('business_category')==='portfolio')>Portfolio or personal brand</option><option value="professional" @selected(old('business_category')==='professional')>Consulting and professional services</option><option value="educational" @selected(old('business_category')==='educational')>Education and training</option><option value="retail" @selected(old('business_category')==='retail')>Retail or products</option></select></label>
            <label class="block text-sm font-semibold">City<input class="field mt-2" name="city" maxlength="120" value="{{ old('city') }}" placeholder="e.g. Jaipur"></label>
            <label class="block text-sm font-semibold">Business website<input class="field mt-2" name="business_website" type="url" value="{{ old('business_website') }}" placeholder="https://example.com"></label>
            <label class="block text-sm font-semibold">Google Business listing<input class="field mt-2" name="business_listing_url" type="url" value="{{ old('business_listing_url') }}" placeholder="Paste the listing URL"></label>
            <label class="block text-sm font-semibold">Business phone<input class="field mt-2" name="phone" type="tel" maxlength="50" value="{{ old('phone') }}"></label>
            <label class="block text-sm font-semibold">Business email<input class="field mt-2" name="email" type="email" maxlength="190" value="{{ old('email') }}"></label>
            <label class="block text-sm font-semibold sm:col-span-2">Address<input class="field mt-2" name="address" maxlength="255" value="{{ old('address') }}"></label>
            <label class="block text-sm font-semibold sm:col-span-2">About the business<textarea class="field mt-2" name="business_description" id="business-description-input" rows="4" maxlength="3000" placeholder="Use your own words. We won't fill in missing facts.">{{ old('business_description') }}</textarea></label>
            <label id="design-styles" class="block text-sm font-semibold sm:col-span-2">Design styles<textarea class="field mt-2" name="design_styles" id="design-styles-input" rows="2" maxlength="1200" placeholder="e.g. Arabic, traditional Indian, bridal, floral or mandala">{{ old('design_styles') }}</textarea><span class="mt-1 block text-xs font-normal text-slate-500">Describe styles your business actually offers.</span></label>
        </div>
    </section>
    <section class="panel p-6 sm:p-8">
        <h2 class="text-lg font-bold text-navy">Social profiles</h2>
        <p class="mt-1 text-sm text-slate-500">A profile may block automated reading. You can provide details manually or upload a file instead.</p>
        <div class="mt-5 grid gap-5 sm:grid-cols-2">
            @foreach(['Instagram', 'Facebook', 'LinkedIn', 'Other'] as $social)
                <label class="block text-sm font-semibold">{{ $social }}<input class="field mt-2" name="social_links[{{ $social }}]" type="url" value="{{ old('social_links.'.$social) }}" placeholder="https://..."></label>
            @endforeach
        </div>
    </section>
    <section class="panel p-6 sm:p-8">
        <h2 class="text-lg font-bold text-navy">Documents and photos</h2>
        <p class="mt-1 text-sm text-slate-500">PDF, TXT, CSV, JPG, PNG, or WebP · up to 8 files · 10 MB per file. Original files stay in private storage.</p>
        <label class="mt-5 flex cursor-pointer flex-col items-center rounded-2xl border-2 border-dashed border-slate-300 bg-slate-50 px-5 py-9 text-center hover:border-teal"><span class="text-2xl text-teal">↑</span><span class="mt-2 font-semibold text-navy">Choose business files and photos</span><span id="file-list" class="mt-1 text-sm text-slate-500">No files selected</span><input class="sr-only" data-file-input="#file-list" type="file" name="files[]" multiple accept=".pdf,.txt,.csv,.jpg,.jpeg,.png,.webp"></label>
    </section>
    <div class="flex items-center justify-between"><a href="{{ route('dashboard') }}" class="text-sm font-semibold text-slate-500">Cancel</a><button class="btn px-6">Save business profile</button></div>
</form>
@endsection

