<?php

namespace App\Http\Requests\Api\V1\Payment;

use App\Http\Requests\Api\BaseApiRequest;
use Illuminate\Validation\Validator;

class SubmitPaymentProofRequest extends BaseApiRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'file' => [
                'required',
                'file',
                'max:'.config('file-management.max_upload_kilobytes'),
                'mimetypes:image/jpeg,image/png,image/webp,application/pdf',
                'extensions:jpg,jpeg,png,webp,pdf',
            ],
            'transaction_reference' => ['nullable', 'string', 'max:150'],
            'note' => ['nullable', 'string', 'max:2000'],
            'payment_status' => ['prohibited'],
            'status' => ['prohibited'],
            'amount' => ['prohibited'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $file = $this->file('file');
                if (! $file || ! str_starts_with((string) $file->getMimeType(), 'image/')) {
                    return;
                }

                if ($file->getSize() > config('file-management.max_image_kilobytes') * 1024) {
                    $validator->errors()->add('file', 'The uploaded image exceeds the allowed size.');
                }

                $size = @getimagesize($file->getRealPath());
                if ($size === false) {
                    $validator->errors()->add('file', 'The uploaded image is invalid.');

                    return;
                }

                [$width, $height] = $size;
                if (
                    $width > config('file-management.max_image_dimension')
                    || $height > config('file-management.max_image_dimension')
                    || $width * $height > config('file-management.max_image_pixels')
                ) {
                    $validator->errors()->add('file', 'The image dimensions exceed the allowed limit.');
                }
            },
        ];
    }
}
