<?php namespace Seiger\sSeo\Tables;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Seiger\sSeo\Models\sRedirect;
use Seiger\sSeo\Support\ManagerAccess;
use Seiger\sSeo\Support\RedirectTarget;

class RedirectsTableData
{
    public function __construct(
        protected array $context = [],
        protected array $state = [],
        protected array $config = [],
    ) {
    }

    public function total(): int
    {
        return (clone $this->redirectsQuery())->toBase()->getCountForPagination();
    }

    public function rows(int $page, int $perPage): array
    {
        return $this->redirectRows(
            $this->redirectsQuery()
                ->forPage(max(1, $page), max(1, $perPage))
                ->get()
        );
    }

    public function filterGroups(): array
    {
        return [];
    }

    public function modalDefaults(): array
    {
        return [
            'old_url' => '',
            'new_url' => '',
            'type' => '301',
            'site_key' => 'all',
        ];
    }

    /** Read only authorized redirect rows for the modal. @since 2.0.0 */
    public function modalData(int $redirectId): array
    {
        ManagerAccess::requireTab('redirects');
        $redirect = sRedirect::query()->find($redirectId);

        if (!$redirect) {
            return $this->modalDefaults();
        }

        return [
            'old_url' => (string) $redirect->old_url,
            'new_url' => (string) $redirect->new_url,
            'type' => (string) $redirect->type,
            'site_key' => (string) $redirect->site_key,
        ];
    }

    /** Check rights, CSRF and registered redirect values even for direct table actions. @since 2.0.0 */
    public function saveModal(array $data, ?int $redirectId = null, string $mode = 'create'): int
    {
        ManagerAccess::requireWrite('redirects');
        $oldUrl = $data['old_url'] ?? null;
        $newUrl = RedirectTarget::normalize($data['new_url'] ?? null);
        $type = $data['type'] ?? null;
        $siteKey = $data['site_key'] ?? 'all';

        if (!is_string($oldUrl) || preg_match('/[\x00-\x1f\x7f]/', $oldUrl)
            || trim($oldUrl, ' /') === '' || mb_strlen($oldUrl) > 255
            || array_diff_key($data, $this->modalDefaults())) {
            throw ValidationException::withMessages(['modalData.old_url' => __('sSeo::global.invalid_redirect_target')]);
        }
        $oldUrl = ltrim(trim($oldUrl), '/');
        if ($newUrl === null || mb_strlen($newUrl) > 255) {
            throw ValidationException::withMessages(['modalData.new_url' => __('sSeo::global.invalid_redirect_target')]);
        }
        if (!in_array($type, ['301', '302', '307', 301, 302, 307], true)) {
            throw ValidationException::withMessages(['modalData.type' => __('sSeo::global.invalid_redirect_target')]);
        }
        if ($siteKey !== 'all' && !in_array($siteKey, array_column($this->availableSites(), 'value'), true)) {
            throw ValidationException::withMessages(['modalData.site_key' => __('sSeo::global.invalid_redirect_target')]);
        }
        $creating = $mode === 'create' && $redirectId === null;
        $editing = $mode === 'edit' && $redirectId > 0;
        if (!$creating && !$editing) {
            throw ValidationException::withMessages(['modalData.old_url' => __('sSeo::global.invalid_redirect_target')]);
        }
        $redirect = $redirectId === null ? new sRedirect() : sRedirect::query()->findOrFail($redirectId);

        $duplicate = sRedirect::query()
            ->where('old_url', $oldUrl)
            ->when($siteKey !== 'all', fn (Builder $query) => $query->whereIn('site_key', [$siteKey, 'all']))
            ->when($redirect->exists, fn (Builder $query) => $query->whereKeyNot((int) $redirect->id))
            ->exists();

        if ($duplicate) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'modalData.old_url' => __('sSeo::global.redirect_exists', ['uri' => $oldUrl]),
            ]);
        }

        $redirect->site_key = $siteKey;
        $redirect->old_url = $oldUrl;
        $redirect->new_url = $newUrl;
        $redirect->type = (int) $type;
        $redirect->save();

        evo()->clearCache('full');

        return (int) $redirect->id;
    }

    /** Resolve the confirmation label after checking permission. @since 2.0.0 */
    public function deleteName(int $redirectId): string
    {
        ManagerAccess::requireTab('redirects');
        return (string) sRedirect::query()->whereKey($redirectId)->value('old_url');
    }

    /** Authorize and verify the request before deleting a redirect. @since 2.0.0 */
    public function deleteRow(int $redirectId): ?string
    {
        ManagerAccess::requireWrite('redirects');
        sRedirect::query()->whereKey($redirectId)->delete();
        evo()->clearCache('full');

        return null;
    }

    /** Offer the current site registry to authorized editors. @since 2.0.0 */
    public function modalOptionsForField(string|array $field): array
    {
        ManagerAccess::requireTab('redirects');
        $name = is_array($field) ? (string) ($field['name'] ?? '') : $field;

        if ($name !== 'site_key') {
            return [];
        }

        return collect([['value' => 'all', 'label' => 'All']])
            ->merge($this->availableSites())
            ->values()
            ->all();
    }

    /** Check access before listing or counting redirect rows. @since 2.0.0 */
    protected function redirectsQuery(): Builder
    {
        ManagerAccess::requireTab('redirects');
        $query = sRedirect::query();
        $search = trim((string) $this->state('search', ''));

        if ($search !== '') {
            $like = '%' . addcslashes(mb_strtolower($search), '\\%_') . '%';
            $query->where(function (Builder $where) use ($query, $like, $search) {
                foreach (['old_url', 'new_url', 'site_key', 'type'] as $column) {
                    $where->orWhereRaw('LOWER(' . $query->getGrammar()->wrap($column) . ') LIKE ?', [$like]);
                }

                if (ctype_digit($search)) {
                    $where->orWhere('id', (int) $search);
                }
            });
        }

        if ($this->applySort($query)) {
            return $query->orderBy('id');
        }

        return $query->orderBy('old_url')->orderBy('id');
    }

    protected function redirectRows(Collection $redirects): array
    {
        return $redirects
            ->map(fn (sRedirect $redirect): array => [
                'id' => (int) $redirect->id,
                'wire_key' => 'sseo-redirect-row-' . $redirect->id,
                'old_url' => (string) $redirect->old_url,
                'new_url' => (string) $redirect->new_url,
                'type' => [
                    'label' => (string) $redirect->type,
                    'tone' => (int) $redirect->type === 301 ? 'success' : 'info',
                ],
                'site_key' => [
                    'label' => (string) $redirect->site_key,
                    'tone' => (string) $redirect->site_key === 'all' ? 'neutral' : 'primary',
                ],
                'updated_at' => optional($redirect->updated_at)->format('Y-m-d H:i'),
            ])
            ->values()
            ->all();
    }

    protected function applySort(Builder $query): bool
    {
        $key = (string) $this->state('sort', $this->config['default_sort'] ?? '');

        if ($key === '') {
            return false;
        }

        $column = collect($this->config['columns'] ?? [])
            ->first(fn ($column) => ($column['key'] ?? null) === $key && ($column['sortable'] ?? false));

        if (!is_array($column)) {
            return false;
        }

        $field = (string) ($column['sort_field'] ?? '');

        if ($field === '') {
            return false;
        }

        $direction = strtolower((string) $this->state('direction', $this->config['default_direction'] ?? 'asc')) === 'desc' ? 'desc' : 'asc';
        $query->orderBy($field, $direction);

        return true;
    }

    protected function availableSites(): array
    {
        if (!class_exists(\Seiger\sMultisite\Models\sMultisite::class) || !evo()->getConfig('check_sMultisite', false)) {
            return [];
        }

        return \Seiger\sMultisite\Models\sMultisite::query()
            ->orderBy('site_name')
            ->get()
            ->map(fn ($site): array => [
                'value' => (string) $site->key,
                'label' => (string) ($site->site_name ?: $site->key),
            ])
            ->all();
    }

    protected function state(string $key, mixed $default = null): mixed
    {
        return data_get($this->state, $key, $default);
    }
}
