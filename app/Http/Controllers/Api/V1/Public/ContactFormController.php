<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Public;

use App\Http\Controllers\Controller;
use App\Http\Requests\Public\ContactFormRequest;
use App\Mail\ContactFormMail;
use App\Models\ContactSubmission;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Mail;

class ContactFormController extends Controller
{
    use ApiResponse;

    public function store(ContactFormRequest $request): JsonResponse
    {
        $data = $request->validated();

        ContactSubmission::create($data);

        Mail::to('iconicwealth2026@gmail.com')->send(new ContactFormMail(
            fullName: $data['full_name'],
            phoneNumber: $data['phone_number'],
            email: $data['email'],
            topic: $data['topic'],
            bodyMessage: $data['message'],
        ));

        return $this->successResponse(message: 'Your message has been sent. We will get back to you shortly.');
    }
}
