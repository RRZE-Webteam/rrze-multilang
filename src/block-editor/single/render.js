import { PluginDocumentSettingPanel } from "@wordpress/edit-post";
import { PanelRow, Button, SelectControl, Spinner } from "@wordpress/components";
import { useEffect, useRef, useState, createInterpolateElement } from "@wordpress/element";
import { dispatch, useSelect } from "@wordpress/data";
import { sprintf, __ } from "@wordpress/i18n";
import apiFetch from "@wordpress/api-fetch";

export default function LanguagePanel() {
    if (typeof rrzeMultilang === "undefined") {
        return <></>;
    }

    const currentPost = useSelect((select) => {
        return Object.assign(
            {},
            select("core/editor").getCurrentPost(),
            rrzeMultilang.currentPost
        );
    });

    const editedMeta = useSelect((select) =>
        select("core/editor").getEditedPostAttribute("meta")
    );

    if (rrzeMultilang.localizablePostTypes.indexOf(currentPost.type) == -1) {
        return <></>;
    }

    const [translations, setTranslations] = useState(currentPost.translations);
    const [candidates, setCandidates] = useState({});
    const [savedLocale, setSavedLocale] = useState(
        currentPost.meta?.["_rrze_multilang_single_locale"] || currentPost.locale
    );
    const [locale, setLocale] = useState(
        editedMeta?.["_rrze_multilang_single_locale"] || currentPost.locale
    );
    const [savingLocale, setSavingLocale] = useState(false);
    const wasAutoDraft = useRef(currentPost.status === "auto-draft");

    useEffect(() => {
        if (wasAutoDraft.current && currentPost.status !== "auto-draft") {
            wasAutoDraft.current = false;
            setSavedLocale(
                currentPost.meta?.["_rrze_multilang_single_locale"] || locale
            );
        }
    }, [currentPost.status, currentPost.meta, locale]);
    const languageOptions = Object.entries(rrzeMultilang.availableLanguages)
        .filter(([code]) => code === locale || !translations[code]?.postId)
        .map(([value, label]) => ({ value, label }));

    useEffect(() => {
        if (!currentPost.id || currentPost.status === "auto-draft" || locale !== savedLocale) {
            return;
        }

        let active = true;
        Object.keys(rrzeMultilang.availableLanguages).forEach((code) => {
            if (code === locale) {
                return;
            }
            apiFetch({
                path: `/rrze-multilang/v1/posts/${currentPost.id}/translation-candidates/${code}`,
            }).then((posts) => {
                if (active) {
                    setCandidates((previous) => ({ ...previous, [code]: posts }));
                }
            }).catch((error) => {
                if (active) {
                    setCandidates((previous) => ({ ...previous, [code]: null }));
                    dispatch("core/notices").createErrorNotice(error.message, { type: "snackbar" });
                }
            });
        });
        return () => { active = false; };
    }, [currentPost.id, currentPost.status, locale, savedLocale, translations]);

    const PostLanguage = () => {
        return (
            <PanelRow>
                <SelectControl
                    label={__("Language", "rrze-multilang")}
                    value={locale}
                    options={languageOptions}
                    disabled={savingLocale}
                    onChange={(value) => {
                        if (!rrzeMultilang.availableLanguages[value] || savingLocale) {
                            return;
                        }

                        setLocale(value);
                        setCandidates({});

                        if (currentPost.status === "auto-draft") {
                            dispatch("core/editor").editPost({
                                meta: {
                                    ...editedMeta,
                                    _rrze_multilang_single_locale: value,
                                },
                            });
                            return;
                        }

                        setSavingLocale(true);
                        apiFetch({
                            path: `/rrze-multilang/v1/posts/${currentPost.id}/locale`,
                            method: "POST",
                            data: { locale: value },
                        }).then((response) => {
                            setSavedLocale(response.locale);
                            rrzeMultilang.currentPost.lang = response.lang;
                            dispatch("core/editor").editPost({
                                meta: {
                                    ...editedMeta,
                                    _rrze_multilang_single_locale: response.locale,
                                },
                            });
                        }).catch((error) => {
                            setLocale(savedLocale);
                            dispatch("core/notices").createErrorNotice(error.message, {
                                type: "snackbar",
                            });
                        }).finally(() => setSavingLocale(false));
                    }}
                />
            </PanelRow>
        );
    };

    const changeTranslation = (code, postId) => {
        const previousTranslation = translations[code] || {};
        if (!postId && !previousTranslation.postId) {
            return;
        }
        if (postId && String(previousTranslation.postId) === postId) {
            return;
        }

        setTranslations((previous) => ({
            ...previous,
            [code]: { ...previous[code], creating: true },
        }));

        apiFetch({
            path: postId
                ? `/rrze-multilang/v1/posts/${currentPost.id}/translations/${code}/link/${postId}`
                : `/rrze-multilang/v1/posts/${currentPost.id}/translations/${code}`,
            method: postId ? "POST" : "DELETE",
        }).then((post) => {
            setTranslations((previous) => ({
                ...previous,
                [code]: postId ? { ...post, creating: false } : {},
            }));
            setCandidates((previous) => ({ ...previous, [code]: undefined }));
            if (postId) {
                dispatch("core/notices").createInfoNotice(
                    __("Translation linked.", "rrze-multilang"),
                    { type: "snackbar", speak: true }
                );
            }
        }).catch((error) => {
            setTranslations((previous) => ({
                ...previous,
                [code]: { ...previous[code], creating: false },
            }));
            dispatch("core/notices").createErrorNotice(error.message, { type: "snackbar" });
        });
    };

    const Translations = () => {
        const listItems = [];

        Object.entries(translations).forEach(([key, value]) => {
            if (!value.postId) {
                return;
            }

            const options = (candidates[key] || []).map((post) => ({
                value: String(post.id),
                label: getCandidateLabel(post),
            }));
            if (!options.some((option) => option.value === String(value.postId))) {
                options.unshift({ value: String(value.postId), label: value.postTitle });
            }

            listItems.push(
                <li key={key}>
                    <SelectControl
                        label={getLanguage(key)}
                        value={String(value.postId)}
                        options={[{ value: "", label: __("None", "rrze-multilang") }, ...options]}
                        disabled={!value.editLink || value.creating || savingLocale || locale !== savedLocale || !Array.isArray(candidates[key])}
                        onChange={(postId) => changeTranslation(key, postId)}
                    />
                    {value.creating && <Spinner />}
                </li>
            );
        });

        const ListItems = (props) => {
            if (props.listItems.length) {
                return <ul>{props.listItems}</ul>;
            } else {
                return <em>{__("None", "rrze-multilang")}</em>;
            }
        };

        return (
            <PanelRow>
                <div style={{ width: "100%" }}>
                    <strong style={{ display: "block" }}>
                        {__("Translations", "rrze-multilang")}
                    </strong>
                    <ListItems listItems={listItems} />
                </div>
            </PanelRow>
        );
    };

    const AddTranslation = () => {
        const addTranslation = (locale) => {
            const translationsAlt = { ...translations };

            translationsAlt[locale] = {
                creating: true,
            };

            setTranslations(translationsAlt);

            apiFetch({
                path: `/rrze-multilang/v1/posts/${currentPost.id}/translations/${locale}`,
                method: "POST",
            }).then((response) => {
                const translationsAlt = { ...translations };

                translationsAlt[locale] = {
                    postId: response[locale].id,
                    postTitle: response[locale].title.raw,
                    editLink: response[locale].edit_link,
                    creating: false,
                };

                setTranslations(translationsAlt);

                dispatch("core/notices").createInfoNotice(
                    __("Translation created.", "rrze-multilang"),
                    {
                        isDismissible: true,
                        type: "snackbar",
                        speak: true,
                        actions: [
                            {
                                url: translationsAlt[locale].editLink,
                                label: __("Edit Post", "rrze-multilang"),
                            },
                        ],
                    }
                );
            });
        };

        const listItems = [];

        Object.keys(rrzeMultilang.availableLanguages).forEach((key) => {
            const value = translations[key] || {};
            if (value.postId || key === locale) {
                return;
            }

            /* translators: %s: Language name. */
            const linkLabelTemplate = __("Link existing %s translation", "rrze-multilang");
            const linkLabel = sprintf(linkLabelTemplate, getLanguage(key));
            const [beforeLanguage, afterLanguage] = linkLabelTemplate.split("%s");

            listItems.push(
                <li key={key}>
                    <strong style={{ display: "block", marginBottom: "8px" }}>
                        {beforeLanguage}<em>{getLanguage(key)}</em>{afterLanguage}
                    </strong>
                    {candidates[key] === undefined && <Spinner />}
                    {Array.isArray(candidates[key]) && candidates[key].length === 0 && (
                        <p style={{ marginBottom: 0 }}>
                            {createInterpolateElement(
                                sprintf(
                                    __("No posts found in %s", "rrze-multilang"),
                                    "<em>" + getLanguage(key) + "</em>"
                                ),
                                { em: <em /> }
                            )}
                        </p>
                    )}
                    {Array.isArray(candidates[key]) && candidates[key].length > 0 && (
                        <SelectControl
                            label={linkLabel}
                            hideLabelFromVision
                            value=""
                            options={[
                                { value: "", label: __("Select a post", "rrze-multilang") },
                                ...candidates[key].map((post) => ({
                                    value: String(post.id),
                                    label: getCandidateLabel(post),
                                })),
                            ]}
                            disabled={value.creating || savingLocale || locale !== savedLocale}
                            onChange={(postId) => changeTranslation(key, postId)}
                        />
                    )}
                    <Button
                        isSecondary
                        style={{
                            display: "inline-block",
                            marginTop: "8px",
                            whiteSpace: "normal",
                            height: "auto",
                            minHeight: "44px",
                            maxWidth: "100%",
                            textAlign: "center",
                        }}
                        disabled={value.creating || savingLocale || locale !== savedLocale}
                        onClick={() => {
                            addTranslation(key);
                        }}
                    >
                        {createInterpolateElement(
                            sprintf(
                                /* translators: %s: Language name. */
                                __("Add new %s translation", "rrze-multilang"),
                                "<em>" + getLanguage(key) + "</em>"
                            ),
                            { em: <em /> }
                        )}
                    </Button>
                    {value.creating && <Spinner />}
                </li>
            );
        });

        if (listItems.length < 1 || "auto-draft" == currentPost.status) {
            return <></>;
        }

        return (
            <PanelRow>
                <ul>{listItems}</ul>
            </PanelRow>
        );
    };

    return (
        <PluginDocumentSettingPanel
            name="rrze-multilang-language-panel"
            title={__("Language", "rrze-multilang")}
            className="rrze-multilang-language-panel"
        >
            <PostLanguage />
            <Translations />
            <AddTranslation />
        </PluginDocumentSettingPanel>
    );
}

const getLanguage = (locale) => {
    return rrzeMultilang.availableLanguages[locale]
        ? rrzeMultilang.availableLanguages[locale]
        : locale;
};

const getCandidateLabel = (post) => {
    return "— ".repeat(post.depth || 0) + post.title;
};
