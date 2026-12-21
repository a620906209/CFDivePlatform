<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class GoogleTokenExchangeRequest extends FormRequest
{
    public function authorize(): bool
    {
        // 呼叫者此時尚未登入，憑證是代碼與 nonce 本身，在 controller 驗證
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:128'],
            'nonce' => ['required', 'string', 'max:128'],
        ];
    }

    /**
     * Laravel 預設的 422 沒有 status 欄位；專案沒有全域轉換，為了不影響其他端點只在這裡覆寫
     */
    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(response()->json([
            'status' => false,
            'message' => '驗證失敗',
            'errors' => $validator->errors(),
        ], 422));
    }
}
