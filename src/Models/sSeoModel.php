<?php namespace Seiger\sSeo\Models;

use Illuminate\Database\Eloquent\Model;
use Seiger\sSeo\Support\DescribesTable;

/**
 * Persist resource SEO with legacy array reads and exact JSON dirty comparison.
 *
 * The payload validator stores literal JSON text without numeric/key coercion.
 * Comparing raw values prevents large JSON integers being considered unchanged
 * after the default array cast would round them to the same PHP float.
 */
class sSeoModel extends Model
{
    use DescribesTable;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 's_seo';
    protected $primaryKey = 'seoid';

    protected $fillable = [
        'resource_id', 'resource_type', 'lang',
        'meta_title', 'meta_description', 'meta_keywords', 'canonical_url',
        'og_title', 'og_description', 'og_image', 'og_type',
        'twitter_card', 'robots', 'structured_data', 'extra_meta',
        'priority', 'changefreq', 'last_modified'
    ];

    protected $casts = [
        'structured_data' => 'array',
        'extra_meta' => 'array',
    ];
    /**
     * Keep distinct validated JSON documents dirty without lossy array-cast comparison.
     *
     * Other attributes retain Eloquent date/type comparison and model lifecycle.
     *
     * @param string $key Attribute name supplied by Eloquent.
     * @return bool Whether the current value is identical to the original storage text.
     * @since 1.4.0
     */
    public function originalIsEquivalent($key)
    {
        if (in_array($key, ['structured_data', 'extra_meta'], true)) {
            return array_key_exists($key, $this->original) && array_key_exists($key, $this->attributes)
                && $this->attributes[$key] === $this->original[$key];
        }
        return parent::originalIsEquivalent($key);
    }
}
