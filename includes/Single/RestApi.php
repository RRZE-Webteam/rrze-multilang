<?php

namespace RRZE\Multilang\Single;

defined('ABSPATH') || exit;

use RRZE\Multilang\Functions;
use RRZE\Multilang\Locale;

class RestApi
{
    public function __construct()
    {
        add_action('rest_api_init', [$this, 'restApiInit']);
    }

    public function restApiInit()
    {
        register_rest_route(
            'rrze-multilang/v1',
            '/languages',
            [
                'methods' => \WP_REST_Server::READABLE,
                'callback' => [$this, 'restLanguages'],
                'permission_callback' => '__return_true',
            ]
        );

        register_rest_route(
            'rrze-multilang/v1',
            '/posts/(?P<id>\d+)/translations',
            [
                'methods' => \WP_REST_Server::READABLE,
                'callback' => [$this, 'restPostTranslations'],
                'permission_callback' => '__return_true',
            ]
        );

        $localePattern = '[a-z]{2,3}(?:_[A-Z]{2}(?:_[A-Za-z0-9]+)?)?';

        register_rest_route(
            'rrze-multilang/v1',
            '/posts/(?P<id>\d+)/locale',
            [
                'methods' => \WP_REST_Server::EDITABLE,
                'callback' => [$this, 'restUpdatePostLocale'],
                'permission_callback' => function (\WP_REST_Request $request) {
                    return current_user_can('edit_post', (int) $request['id']);
                },
            ]
        );

        register_rest_route(
            'rrze-multilang/v1',
            '/posts/(?P<id>\d+)/translation-candidates/(?P<locale>' . $localePattern . ')',
            [
                'methods' => \WP_REST_Server::READABLE,
                'callback' => [$this, 'restTranslationCandidates'],
                'permission_callback' => function (\WP_REST_Request $request) {
                    return current_user_can('edit_post', (int) $request['id'])
                        && current_user_can('rrze_multilang_access_locale', $request['locale']);
                },
            ]
        );

        register_rest_route(
            'rrze-multilang/v1',
            '/posts/(?P<id>\d+)/translations/(?P<locale>' . $localePattern . ')/link/(?P<candidate>\d+)',
            [
                'methods' => \WP_REST_Server::CREATABLE,
                'callback' => [$this, 'restLinkPostTranslation'],
                'permission_callback' => function (\WP_REST_Request $request) {
                    return current_user_can('edit_post', (int) $request['id'])
                        && current_user_can('edit_post', (int) $request['candidate'])
                        && current_user_can('rrze_multilang_access_locale', $request['locale']);
                },
            ]
        );

        register_rest_route(
            'rrze-multilang/v1',
            '/posts/(?P<id>\d+)/translations/(?P<locale>' . $localePattern . ')',
            [
                'methods' => \WP_REST_Server::DELETABLE,
                'callback' => [$this, 'restUnlinkPostTranslation'],
                'permission_callback' => function (\WP_REST_Request $request) {
                    return current_user_can('edit_post', (int) $request['id'])
                        && current_user_can('rrze_multilang_access_locale', $request['locale']);
                },
            ]
        );

        register_rest_route(
            'rrze-multilang/v1',
            '/posts/(?P<id>\d+)/translations/(?P<locale>' . $localePattern . ')',
            [
                'methods' => \WP_REST_Server::CREATABLE,
                'callback' => [$this, 'restCreatePostTranslation'],
                'permission_callback' => function (\WP_REST_Request $request) {
                    $locale = $request->get_param('locale');

                    if (current_user_can('rrze_multilang_access_locale', $locale)) {
                        return true;
                    } else {
                        return new \WP_Error(
                            'rrze_multilang_locale_forbidden',
                            __('You are not allowed to access posts in the requested locale.', 'rrze-multilang'),
                            ['status' => 403]
                        );
                    }
                },
            ]
        );
    }

    public function restUpdatePostLocale(\WP_REST_Request $request)
    {
        $post = get_post((int) $request['id']);
        $locale = $request->get_param('locale');

        if (
            !$post
            || !Post::isLocalizablePostType($post->post_type)
            || $post->post_status === 'auto-draft'
            || !is_string($locale)
            || !Locale::isAvailableLocale($locale)
            || !current_user_can('rrze_multilang_access_locale', $locale)
        ) {
            return new \WP_Error('rrze_multilang_locale_invalid', __('The requested locale is not available.', 'rrze-multilang'), ['status' => 400]);
        }

        $translations = Post::getPostTranslations($post->ID);
        if (isset($translations[$locale])) {
            return new \WP_Error('rrze_multilang_locale_occupied', __('A translation already exists in this language.', 'rrze-multilang'), ['status' => 409]);
        }

        if (!update_post_meta($post->ID, '_rrze_multilang_single_locale', $locale)
            && get_post_meta($post->ID, '_rrze_multilang_single_locale', true) !== $locale) {
            return new \WP_Error('rrze_multilang_locale_save_failed', __('Failed to save the language.', 'rrze-multilang'), ['status' => 500]);
        }

        return rest_ensure_response([
            'locale' => $locale,
            'lang' => Locale::langSlug($locale),
        ]);
    }

    private function validTranslationPair($post, $candidate, $locale)
    {
        $existing = $post ? (Post::getPostTranslations($post->ID)[$locale] ?? null) : null;

        return $post && $candidate
            && $post->ID !== $candidate->ID
            && Post::isLocalizablePostType($post->post_type)
            && $post->post_type === $candidate->post_type
            && Locale::isAvailableLocale($locale)
            && Post::getPostLocale($candidate->ID) === $locale
            && Post::getPostLocale($post->ID) !== $locale
            && !in_array($candidate->post_status, ['trash', 'auto-draft'], true)
            && (($existing && $existing->ID === $candidate->ID)
                || !Post::getPostTranslations($candidate->ID));
    }

    public function restTranslationCandidates(\WP_REST_Request $request)
    {
        $post = get_post((int) $request['id']);
        $locale = $request['locale'];

        if (!$post || !Post::isLocalizablePostType($post->post_type) || !Locale::isAvailableLocale($locale)) {
            return new \WP_Error('rrze_multilang_invalid_request', __('Invalid translation request.', 'rrze-multilang'), ['status' => 400]);
        }

        $query = new \WP_Query([
            'post_type' => $post->post_type,
            'post_status' => array_diff(get_post_stati(), ['trash', 'auto-draft', 'inherit']),
            'posts_per_page' => -1,
            'fields' => 'ids',
            'rrze_multilang_suppress_locale_query' => true,
        ]);

        $candidates = [];
        $currentTranslation = Post::getPostTranslations($post->ID)[$locale] ?? null;
        foreach ($query->posts as $candidateId) {
            if (!current_user_can('edit_post', $candidateId)
                && (!$currentTranslation || $currentTranslation->ID !== $candidateId)) {
                continue;
            }
            $candidate = get_post($candidateId);
            if ($this->validTranslationPair($post, $candidate, $locale)) {
                $candidates[] = [
                    'id' => $candidateId,
                    'title' => $candidate->post_title ?: __('(no title)', 'rrze-multilang'),
                    'parentId' => (int) $candidate->post_parent,
                    'menuOrder' => (int) $candidate->menu_order,
                ];
            }
        }

        return rest_ensure_response($this->orderTranslationCandidates(
            $candidates,
            is_post_type_hierarchical($post->post_type)
        ));
    }

    private function orderTranslationCandidates(array $candidates, bool $hierarchical): array
    {
        if (!$hierarchical) {
            return array_map(static function ($candidate) {
                return [
                    'id' => $candidate['id'],
                    'title' => $candidate['title'],
                    'depth' => 0,
                ];
            }, $candidates);
        }

        $byId = array_column($candidates, null, 'id');
        $children = [];
        foreach ($candidates as $candidate) {
            $parentId = isset($byId[$candidate['parentId']])
                ? $candidate['parentId'] : 0;
            $children[$parentId][] = $candidate;
        }

        foreach ($children as &$siblings) {
            usort($siblings, static function ($a, $b) {
                return ($a['menuOrder'] <=> $b['menuOrder'])
                    ?: strnatcasecmp($a['title'], $b['title'])
                    ?: ($a['id'] <=> $b['id']);
            });
        }
        unset($siblings);

        $ordered = [];
        $visited = [];
        $walk = function ($parentId, $depth) use (&$walk, &$ordered, &$visited, $children) {
            foreach ($children[$parentId] ?? [] as $candidate) {
                if (isset($visited[$candidate['id']])) {
                    continue;
                }
                $visited[$candidate['id']] = true;
                $ordered[] = [
                    'id' => $candidate['id'],
                    'title' => $candidate['title'],
                    'depth' => $depth,
                ];
                $walk($candidate['id'], $depth + 1);
            }
        };

        $walk(0, 0);
        foreach ($byId as $candidateId => $candidate) {
            if (!isset($visited[$candidateId])) {
                $walk($candidate['parentId'], 0);
                $walk($candidateId, 0);
            }
        }

        return $ordered;
    }

    public function restLinkPostTranslation(\WP_REST_Request $request)
    {
        $post = get_post((int) $request['id']);
        $candidate = get_post((int) $request['candidate']);
        $locale = $request['locale'];
        $existing = $post ? (Post::getPostTranslations($post->ID)[$locale] ?? null) : null;

        if (!$this->validTranslationPair($post, $candidate, $locale)) {
            return new \WP_Error('rrze_multilang_invalid_translation', __('This post cannot be linked as a translation.', 'rrze-multilang'), ['status' => 400]);
        }

        if ($existing && !current_user_can('edit_post', $existing->ID)) {
            return new \WP_Error('rrze_multilang_translation_forbidden', __('You are not allowed to edit this translation.', 'rrze-multilang'), ['status' => 403]);
        }

        $source = get_post_meta($post->ID, '_rrze_multilang_single_source', true);
        if (!$source) {
            $source = get_the_guid($post->ID) ?: (string) $post->ID;
            update_post_meta($post->ID, '_rrze_multilang_single_source', $source);
            foreach (Post::getPostTranslations($post->ID) as $translation) {
                update_post_meta($translation->ID, '_rrze_multilang_single_source', $source);
            }
        }

        if (!$existing || $existing->ID !== $candidate->ID) {
            $candidateSource = get_post_meta($candidate->ID, '_rrze_multilang_single_source', true);
            if (!update_post_meta($candidate->ID, '_rrze_multilang_single_source', $source)) {
                return new \WP_Error('rrze_multilang_link_failed', __('Failed to link the translation.', 'rrze-multilang'), ['status' => 500]);
            }

            if ($existing && !$this->detachTranslation($existing)) {
                if ($candidateSource) {
                    update_post_meta($candidate->ID, '_rrze_multilang_single_source', $candidateSource);
                } else {
                    delete_post_meta($candidate->ID, '_rrze_multilang_single_source');
                }
                return new \WP_Error('rrze_multilang_unlink_failed', __('Failed to unlink the previous translation.', 'rrze-multilang'), ['status' => 500]);
            }
        }

        return rest_ensure_response([
            'postId' => $candidate->ID,
            'postTitle' => $candidate->post_title ?: __('(no title)', 'rrze-multilang'),
            'editLink' => get_edit_post_link($candidate->ID, 'raw'),
        ]);
    }

    private function detachTranslation($post)
    {
        $newSource = 'rrze-multilang-' . wp_generate_uuid4();
        return (bool) update_post_meta($post->ID, '_rrze_multilang_single_source', $newSource);
    }

    public function restUnlinkPostTranslation(\WP_REST_Request $request)
    {
        $post = get_post((int) $request['id']);
        $locale = $request['locale'];
        $existing = $post ? (Post::getPostTranslations($post->ID)[$locale] ?? null) : null;

        if (!$post || !Post::isLocalizablePostType($post->post_type)
            || !Locale::isAvailableLocale($locale) || !$existing
            || !current_user_can('edit_post', $existing->ID)) {
            return new \WP_Error('rrze_multilang_invalid_translation', __('This translation cannot be unlinked.', 'rrze-multilang'), ['status' => 400]);
        }

        if (!$this->detachTranslation($existing)) {
            return new \WP_Error('rrze_multilang_unlink_failed', __('Failed to unlink the translation.', 'rrze-multilang'), ['status' => 500]);
        }

        return rest_ensure_response(['postId' => $existing->ID]);
    }

    public function restLanguages(\WP_REST_Request $request)
    {
        if (!function_exists('wp_get_available_translations')) {
            require_once ABSPATH . 'wp-admin/includes/translation-install.php';
        }

        $availableTranslations = wp_get_available_translations();

        $localAvailableLocales = Locale::availableLocales();

        $availableTranslations = array_intersect_key(
            $availableTranslations,
            array_flip($localAvailableLocales)
        );

        return rest_ensure_response($availableTranslations);
    }

    public function restPostTranslations(\WP_REST_Request $request)
    {
        $postId = $request->get_param('id');

        $post = get_post($postId);

        if (!$post) {
            return new \WP_Error(
                'rrze_multilang_post_not_found',
                __('The requested post was not found.', 'rrze-multilang'),
                ['status' => 404]
            );
        }

        if (!Post::isLocalizablePostType($post->post_type)) {
            return new \WP_Error(
                'rrze_multilang_post_type_invalid',
                __('The requested post type is not localizable.', 'rrze-multilang'),
                ['status' => 400]
            );
        }

        $postType_object = get_post_type_object($post->post_type);
        $edit_post_cap = $postType_object->cap->edit_post;

        if (
            !current_user_can($edit_post_cap, $post->ID)
            && 'publish' !== get_post_status($post)
        ) {
            return new \WP_Error(
                'rrze_multilang_post_not_found',
                __('The requested post was not found.', 'rrze-multilang'),
                ['status' => 404]
            );
        }

        $response = [];
        $translations = Post::getPostTranslations($post);

        foreach ($translations as $locale => $translation) {
            if (
                !current_user_can('edit_post', $translation->ID)
                && 'publish' !== get_post_status($translation)
            ) {
                continue;
            }

            $response[$locale] = [
                'lang' => ['tag' => Locale::languageTag($locale)],
                'id' => $translation->ID,
                'link' => get_permalink($translation->ID),
                'slug' => $translation->post_name,
                'type' => $translation->post_type,
                'date' => mysql_to_rfc3339($translation->post_date),
                'date_gmt' => mysql_to_rfc3339($translation->post_date_gmt),
                'modified' => mysql_to_rfc3339($translation->post_modified),
                'modified_gmt' => mysql_to_rfc3339($translation->post_modified_gmt),
                'guid' => ['rendered' => '', 'raw' => ''],
                'title' => ['rendered' => '', 'raw' => ''],
                'content' => ['rendered' => '', 'raw' => ''],
                'excerpt' => ['rendered' => '', 'raw' => ''],
            ];

            $lang = Locale::getLanguage($locale);
            $lang = empty($lang) ? $locale : $lang;
            $response[$locale]['lang']['name'] = $lang;

            if (!empty($translation->guid)) {
                $response[$locale]['guid']['rendered'] =
                    apply_filters('get_the_guid', $translation->guid);

                if (current_user_can($edit_post_cap, $translation->ID)) {
                    $response[$locale]['guid']['raw'] = $translation->guid;
                }
            }

            if (!empty($translation->post_title)) {
                $response[$locale]['title']['rendered'] =
                    get_the_title($translation->ID);

                if (current_user_can($edit_post_cap, $translation->ID)) {
                    $response[$locale]['title']['raw'] = $translation->post_title;
                }
            }

            if (!empty($translation->post_content)) {
                $response[$locale]['content']['rendered'] = apply_filters(
                    'the_content',
                    $translation->post_content
                );

                if (current_user_can($edit_post_cap, $translation->ID)) {
                    $response[$locale]['content']['raw'] = $translation->post_content;
                }
            }

            if (!empty($translation->post_excerpt)) {
                $response[$locale]['excerpt']['rendered'] = apply_filters(
                    'the_excerpt',
                    apply_filters('get_the_excerpt', $translation->post_excerpt)
                );

                if (current_user_can($edit_post_cap, $translation->ID)) {
                    $response[$locale]['excerpt']['raw'] = $translation->post_excerpt;
                }
            }
        }

        return rest_ensure_response($response);
    }

    public function restCreatePostTranslation(\WP_REST_Request $request)
    {
        $postId = $request->get_param('id');

        $post = get_post($postId);

        if (!$post) {
            return new \WP_Error(
                'rrze_multilang_post_not_found',
                __('The requested post was not found.', 'rrze-multilang'),
                ['status' => 404]
            );
        }

        if (!Post::isLocalizablePostType($post->post_type)) {
            return new \WP_Error(
                'rrze_multilang_post_type_invalid',
                __('The requested post type is not localizable.', 'rrze-multilang'),
                ['status' => 400]
            );
        }

        $locale = $request->get_param('locale');

        if (!Locale::isAvailableLocale($locale)) {
            return new \WP_Error(
                'rrze_multilang_locale_invalid',
                __('The requested locale is not available.', 'rrze-multilang'),
                ['status' => 400]
            );
        }

        $newPostId = Post::duplicatePost($post, $locale);

        if (!$newPostId) {
            return new \WP_Error(
                'rrze_multilang_post_duplication_failed',
                __('Failed to duplicate a post.', 'rrze-multilang'),
                ['status' => 500]
            );
        }

        $newPost = get_post($newPostId);
        $response = [];

        $response[$locale] = [
            'lang' => ['tag' => Locale::languageTag($locale)],
            'id' => $newPost->ID,
            'link' => get_permalink($newPost->ID),
            'edit_link' => get_edit_post_link($newPost->ID, 'raw'),
            'slug' => $newPost->post_name,
            'type' => $newPost->post_type,
            'date' => mysql_to_rfc3339($newPost->post_date),
            'date_gmt' => mysql_to_rfc3339($newPost->post_date_gmt),
            'modified' => mysql_to_rfc3339($newPost->post_modified),
            'modified_gmt' => mysql_to_rfc3339($newPost->post_modified_gmt),
            'guid' => ['rendered' => '', 'raw' => $newPost->guid],
            'title' => ['rendered' => '', 'raw' => $newPost->post_title],
            'content' => ['rendered' => '', 'raw' => $newPost->post_content],
            'excerpt' => ['rendered' => '', 'raw' => $newPost->post_excerpt],
        ];

        $lang = Locale::getLanguage($locale);
        $lang = empty($lang) ? $locale : $lang;
        $response[$locale]['lang']['name'] = $lang;

        if (!empty($newPost->guid)) {
            $response[$locale]['guid']['rendered'] =
                apply_filters('get_the_guid', $newPost->guid);
        }

        if (!empty($newPost->post_title)) {
            $response[$locale]['title']['rendered'] =
                get_the_title($newPost->ID);
        }

        if (!empty($newPost->post_content)) {
            $response[$locale]['content']['rendered'] =
                apply_filters('the_content', $newPost->post_content);
        }

        if (!empty($newPost->post_excerpt)) {
            $response[$locale]['excerpt']['rendered'] = apply_filters(
                'the_excerpt',
                apply_filters('get_the_excerpt', $newPost->post_excerpt)
            );
        }

        //$postTypeObj = get_post_type_object($newPost->post_type);
        //$postTypeLabel = $postTypeObj->labels->singular_name;

        Functions::flashAdminNotice(
            sprintf(
                /* translators: %s: The language of the added translation. */
                __('A %s translation has been added.', 'rrze-multilang'),
                $lang
            ),
            'updated'
        );

        return rest_ensure_response($response);
    }
}
