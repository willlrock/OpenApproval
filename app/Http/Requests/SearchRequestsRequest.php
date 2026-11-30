<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SearchRequestsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // Authentication and role checks remain in route middleware.
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:200', 'not_regex:/\x00/'],
            'direction' => ['nullable', 'in:asc,desc'],
            'sort' => ['nullable', 'in:id,created_at,total_price,status,name'],
            'project_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'in:draft,pending_approval,approval_paused,revision_requested,pending_supply,approved,paid,rejected,cancelled,forwarded'],
            'type' => ['nullable', 'in:approval,expense,supply,management_document'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', ...($this->filled('date_from') ? ['after_or_equal:date_from'] : [])],
            'transaction_type' => ['nullable', 'in:cash,bank'],
            'tranche_status' => ['nullable', 'in:pending,paid,failed,cash_ready,cash_disputed'],
        ];
    }

    public function messages(): array
    {
        return ['search.string' => 'Введите текст для поиска.', 'search.max' => 'Поисковый запрос должен быть не длиннее 200 символов.',
            'search.not_regex' => 'В поисковом запросе есть недопустимый символ.',
            'direction.in' => 'Выберите направление сортировки по возрастанию или убыванию.',
            'sort.in' => 'Выберите доступное поле сортировки.',
            'date_format' => 'Укажите корректную дату в формате ГГГГ-ММ-ДД.',
            'date_to.after_or_equal' => 'Конец периода должен быть не раньше его начала.',
            'in' => 'Выберите доступное значение фильтра.',
            'project_id.integer' => 'Выберите корректный проект.',
            'project_id.min' => 'Выберите корректный проект.'];
    }
}
