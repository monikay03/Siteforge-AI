<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'SiteForge AI') · SiteForge AI</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script>tailwind.config={theme:{extend:{colors:{navy:'#102a43',teal:'#0f9f91',mist:'#f3f7f8'}}}};</script>
    <style>
        body{font-family:Inter,ui-sans-serif,system-ui,-apple-system,"Segoe UI",sans-serif;background:#f3f7f8;color:#142b3b}
        .panel{background:#fff;border:1px solid #e1e9ec;border-radius:18px;box-shadow:0 8px 24px rgba(16,42,67,.045)}
        .field{width:100%;border:1px solid #cbd8dd;border-radius:10px;padding:11px 13px;background:#fff;color:#142b3b;outline:none}
        .field:focus{border-color:#0f9f91;box-shadow:0 0 0 3px rgba(15,159,145,.13)}
        .btn{display:inline-flex;align-items:center;justify-content:center;border-radius:10px;background:#0f9f91;color:white;font-weight:650;padding:11px 16px;transition:.15s}
        .btn:hover{background:#087f76}.btn-soft{background:#e6f5f3;color:#087f76}.btn-soft:hover{background:#d5eeeb}
        .guided-target{outline:3px solid rgba(15,159,145,.48);outline-offset:5px;box-shadow:0 0 0 8px rgba(15,159,145,.09);transition:outline-color .35s,box-shadow .35s}
        [id]{scroll-margin-top:24px}
    </style>
</head>
<body class="min-h-screen">
<header class="border-b border-slate-200 bg-white"><div class="mx-auto flex max-w-7xl items-center justify-between px-5 py-4">
    <a href="{{ auth()->check() ? route('dashboard') : route('login') }}" class="flex items-center gap-3"><span class="grid h-10 w-10 place-items-center rounded-xl bg-navy text-lg font-black text-white">S</span><span><strong class="block text-navy">SiteForge AI</strong><small class="text-slate-500">AI Builds My Website</small></span></a>
    @auth<div class="flex items-center gap-4"><span class="hidden text-sm text-slate-600 sm:inline">{{ auth()->user()->name }}</span><form method="post" action="{{ route('logout') }}">@csrf<button class="text-sm font-semibold text-slate-600 hover:text-teal">Sign out</button></form></div>@else<a class="text-sm font-semibold text-teal" href="{{ route('login') }}">Sign in</a>@endauth
</div></header>
<main class="mx-auto max-w-7xl px-5 py-8 sm:py-10">
    @if(session('notice'))<div class="mb-6 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ session('notice') }}</div>@endif
    @if($errors->any())<div class="mb-6 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800"><p class="font-semibold">Please check the highlighted information.</p><ul class="mt-1 list-inside list-disc">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    @yield('content')
</main>
<footer class="mx-auto max-w-7xl px-5 pb-8 text-xs text-slate-500">SiteForge AI · Your sources stay attached to your projects.</footer>
<script>
document.querySelectorAll('[data-file-input]').forEach(input=>input.addEventListener('change',()=>{const out=document.querySelector(input.dataset.fileInput);if(out)out.textContent=[...input.files].map(f=>f.name).join(' · ')||'No files selected';}));
let dirty=false;document.querySelectorAll('[data-track-dirty]').forEach(form=>{form.addEventListener('input',()=>dirty=true);form.addEventListener('change',()=>dirty=true);form.addEventListener('submit',()=>dirty=false)});window.addEventListener('beforeunload',event=>{if(dirty){event.preventDefault();event.returnValue=''}});
document.querySelectorAll('[data-preview-width]').forEach(button=>button.addEventListener('click',()=>{const frame=document.querySelector('[data-website-preview]');if(!frame)return;frame.style.width=button.dataset.previewWidth;frame.style.maxWidth='100%';document.querySelectorAll('[data-preview-width]').forEach(control=>control.setAttribute('aria-pressed',String(control===button)))}));
const themeSelect=document.querySelector('[data-theme-select]'),sitePreview=document.querySelector('[data-website-preview]');themeSelect?.addEventListener('change',()=>{if(!sitePreview)return;const url=new URL(sitePreview.dataset.themePreviewBase||sitePreview.src,location.origin);url.searchParams.set('theme',themeSelect.value);sitePreview.src=url.toString()});
const serviceList=document.querySelector('[data-service-list]'),serviceTemplate=document.getElementById('service-template');
function renumberServices(){if(!serviceList)return;serviceList.querySelectorAll('[data-service-row]').forEach((row,index)=>{row.querySelectorAll('[name]').forEach(input=>input.name=input.name.replace(/services\[(?:\d+|__INDEX__)\]/,`services[${index}]`));})}
document.querySelector('[data-add-service]')?.addEventListener('click',()=>{if(!serviceList||!serviceTemplate)return;const row=serviceTemplate.content.firstElementChild.cloneNode(true);row.querySelectorAll('[name]').forEach(input=>input.name=input.name.replace('__INDEX__',serviceList.children.length));serviceList.append(row);renumberServices();row.querySelector('input')?.focus()});
serviceList?.addEventListener('click',event=>{const button=event.target.closest('button');if(!button)return;const row=button.closest('[data-service-row]');if(button.matches('[data-service-remove]')){if(confirm('Remove this service?'))row.remove()}renumberServices()});
renumberServices();
if(location.hash){let target;try{target=document.getElementById(decodeURIComponent(location.hash.slice(1)))}catch{}if(!target){target=document.getElementById('business-information');const notice=document.createElement('div');notice.className='mb-4 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900';notice.setAttribute('role','status');notice.textContent='That section is not available in this workspace yet. Start with Business Information or upload the relevant file.';document.querySelector('main')?.prepend(notice)}if(target){target.setAttribute('tabindex','-1');target.scrollIntoView({behavior:'smooth',block:'start'});target.focus({preventScroll:true});target.classList.add('guided-target');window.setTimeout(()=>target.classList.remove('guided-target'),3500)}}
</script>
</body></html>
