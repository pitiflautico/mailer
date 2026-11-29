<?php

// Only the keys that differ from Livewire's defaults; the rest comes from the package config.
return [

    /*
    | Temporary uploads: MailCore has no file upload fields, but every Livewire component (the Filament
    | login page included) can hand out a signed upload URL. Attackers used it to drop PHP webshells into
    | storage/app/livewire-tmp (none ran: that folder is not served). Only small images and PDFs are
    | accepted now, and the endpoint is throttled harder than the default 60/min.
    */
    'temporary_file_upload' => [
        'disk' => null,
        'rules' => ['required', 'file', 'max:5120', 'mimes:png,jpg,jpeg,gif,webp,pdf'],
        'directory' => null,
        'middleware' => 'throttle:10,1',
        'preview_mimes' => ['png', 'gif', 'jpg', 'jpeg', 'webp'],
        'max_upload_time' => 5,
        'cleanup' => true,
    ],

];
