<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

class StoreCampaignRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'category_id' => ['required', 'integer', 'exists:categories,id'],
            'title' => ['required', 'string', 'max:100'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:255', Rule::unique('campaigns', 'slug')],
            'description' => ['required', 'string'],
            'target_amount' => ['required', 'numeric', 'min:100000', 'max:9999999999999.99'],
            'deadline' => ['required', 'date', 'after_or_equal:'.today()->toDateString()],
            'video_url' => ['nullable', 'url', 'max:255', 'regex:/^https?:\/\/(www\.)?(youtube\.com|youtu\.be|vimeo\.com)\//i'],
            'photos' => ['required', 'array', 'min:1', 'max:5'],
            'photos.*' => ['required', function (string $attribute, mixed $value, \Closure $fail): void {
                if ($value instanceof UploadedFile) {
                    if (! $value->isValid() || ! str_starts_with((string) $value->getMimeType(), 'image/')) {
                        $fail('Setiap foto harus berupa file gambar yang valid.');
                    } elseif ($value->getSize() > 5 * 1024 * 1024) {
                        $fail('Ukuran setiap foto maksimal 5 MB.');
                    }

                    return;
                }

                if (! is_string($value) || ! filter_var($value, FILTER_VALIDATE_URL)) {
                    $fail('Setiap foto harus berupa upload gambar atau URL gambar yang valid.');
                } elseif (strlen($value) > 2048) {
                    $fail('URL foto maksimal 2048 karakter.');
                }
            }],
        ];
    }
}
