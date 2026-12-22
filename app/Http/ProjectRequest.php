<?php

namespace App\Http;

use App\Projects\Dictionary;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use stdClass;

/** Структура JSON и уникальность после нормализации. Возвращаем первую ошибку по порядку обхода. */
final class ProjectRequest extends FormRequest
{
    private array $messagesRu;
    private array $owners = [];
    private array $domains = [];
    private array $members = [];

    /** Исходное тело сохраняет NUL до trim и различает пустые объекты и списки. */
    protected function prepareForValidation(): void
    {
        $this->messagesRu = require resource_path('projects.ru.php');
        $input = $this->isJson() ? json_decode($this->getContent()) : null;
        $this->checkObject($input, '', ['brand', 'competitors']);
        $this->members[] = $this->member($input->brand ?? null, 'brand');
        if (!is_array($input->competitors ?? null) || count($input->competitors) > 50) {
            $this->reject('competitors', 'competitors');
        }
        foreach ($input->competitors as $i => $competitor) {
            $this->members[] = $this->member($competitor, "competitors.$i");
        }
    }

    /** @return list<array{domain:?string,names:list<array{display_name:string,name_key:string}>}> Бренд первым. */
    public function members(): array
    {
        return $this->members;
    }

    /** @param list<string> $allowed Поля каждого объекта перечислены явно, включая корень. */
    private function checkObject(mixed $value, string $path, array $allowed): void
    {
        if (!$value instanceof stdClass) {
            $this->reject($path ?: 'body', 'object');
        }
        foreach ($value as $key => $_) {
            if (!in_array($key, $allowed, true)) {
                $this->reject($path === '' ? $key : "$path.$key", 'unknown');
            }
        }
    }

    /** @return array{domain:?string,names:list<array{display_name:string,name_key:string}>} Только конкурент может не иметь домена. */
    private function member(mixed $item, string $path): array
    {
        $this->checkObject($item, $path, ['name', 'domain', 'aliases']);
        $aliases = property_exists($item, 'aliases') ? $item->aliases : [];
        if (!is_array($aliases) || count($aliases) > 20) {
            $this->reject("$path.aliases", 'aliases');
        }
        $names = [];
        foreach ([$item->name ?? null, ...$aliases] as $i => $value) {
            $field = $i === 0 ? "$path.name" : "$path.aliases.".($i - 1);
            $name = Dictionary::name($value) ?? $this->reject($field, 'name');
            $key = $name['name_key'];
            if (isset($this->owners[$key])) {
                $this->reject($field, $this->owners[$key]);
            }
            $this->owners[$key] = $path === 'brand' ? 'brand' : 'competitor';
            $names[] = $name;
        }

        $domain = null;
        if ($path === 'brand' || isset($item->domain)) {
            $domain = Dictionary::domain($item->domain ?? null) ?? $this->reject("$path.domain", 'domain');
            if (isset($this->domains[$domain])) {
                $this->reject("$path.domain", 'duplicateDomain');
            }
            $this->domains[$domain] = true;
        }

        return compact('domain', 'names');
    }

    /** Не отражаем содержимое полей и не перехватываем исключения хранилища. */
    private function reject(string $path, string $reason): never
    {
        throw new HttpResponseException(response()->json([
            'message' => $this->messagesRu['message'],
            'errors' => (object) [$path => [$this->messagesRu[$reason]]],
        ], 422));
    }
}
