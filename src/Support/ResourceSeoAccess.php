<?php namespace Seiger\sSeo\Support;

use Closure;
use EvolutionCMS\Core;
use Illuminate\Support\Facades\DB;
use Seiger\sCommerce\Services\ManagerAccess;

/**
 * Inherit owning-resource edit permissions at manager SEO entry points.
 *
 * Document privacy is checked for the selected ID in manager context. Commerce
 * delegates its catalog action policy when available; legacy commerce and
 * articles use their existing module permission. No new SEO capability is added.
 *
 * @since 1.4.0
 */
class ResourceSeoAccess
{
    private Closure $catalogPolicy;

    /**
     * Bind the current CMS and the owning commerce catalog authorization adapter.
     *
     * @param Core $core Manager identity and effective permissions.
     * @param (Closure(): bool)|null $catalogPolicy Optional owning-module adapter.
     * @since 1.4.0
     */
    public function __construct(private Core $core, ?Closure $catalogPolicy = null)
    {
        $this->catalogPolicy = $catalogPolicy ?? static fn (): bool =>
            !class_exists(ManagerAccess::class) || ManagerAccess::allows('contentSave');
    }

    /**
     * Admit only an existing resource that this manager may edit.
     *
     * Creation mode belongs only to the trusted document save event, never POST.
     * Resource queries precede SEO reads/writes and never depend on request host.
     *
     * @param mixed $id Positive integer or its canonical decimal representation.
     * @param mixed $type One of document, product, article.
     * @param bool $creatingDocument Whether the server event reports a new document.
     * @return bool Whether the manager may edit this target's SEO.
     * @since 1.4.0
     */
    public function allows(mixed $id, mixed $type, bool $creatingDocument = false): bool
    {
        if (!self::isIdentifier($id)
            || !is_string($type) || !in_array($type, ['document', 'product', 'article'], true)) {
            return false;
        }
        if (!$this->core->isLoggedIn('mgr') || !self::isIdentifier($this->core->getLoginUserID('mgr'))
            || !$this->core->hasPermission('access_permissions', 'mgr')) {
            return false;
        }

        if ($type === 'document') {
            if (!$this->core->hasPermission($creatingDocument ? 'new_document' : 'edit_document', 'mgr')
                || !$this->core->hasPermission('save_document', 'mgr')) {
                return false;
            }
            $document = DB::table('site_content')->where('id', (int)$id)->first(['privatemgr', 'deleted']);
            if (!$document || (int)$document->deleted !== 0) {
                return false;
            }
            if ((int)$document->privatemgr === 0 || (int)($_SESSION['mgrRole'] ?? 0) === 1) {
                return true;
            }
            $groups = array_values(array_filter((array)($_SESSION['mgrDocgroups'] ?? []),
                static fn (mixed $group): bool => (is_int($group) || (is_string($group) && ctype_digit($group))) && (int)$group > 0
            ));
            return $groups !== [] && DB::table('document_groups')
                ->where('document', (int)$id)->whereIn('document_group', $groups)->exists();
        }

        if (!$this->core->hasPermission('exec_module', 'mgr')) {
            return false;
        }
        if ($type === 'product') {
            return $this->core->getConfig('check_sCommerce', false)
                && ($this->catalogPolicy)()
                && DB::table('s_products')->where('id', (int)$id)->exists();
        }
        return $this->core->getConfig('check_sArticles', false)
            && DB::table('s_articles')->where('id', (int)$id)->exists();
    }

    /**
     * Reject coercible, overflowing, and nonpositive identities before any query.
     *
     * @param mixed $id Session or resource identity.
     * @return bool Whether this is a canonical positive integer identity.
     * @since 1.4.0
     */
    private static function isIdentifier(mixed $id): bool
    {
        return (is_int($id) || (is_string($id) && preg_match('/^[1-9][0-9]*$/D', $id)))
            && filter_var($id, FILTER_VALIDATE_INT) !== false && (int)$id > 0;
    }
}
