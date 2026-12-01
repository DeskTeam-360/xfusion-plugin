<?php
/**
 * Front-end script printed in <head> on every page (company_detect).
 *
 * Fetches get_company_info, applies the company logo/QR, the Prev/Next/Close buttons and pre-fills
 * Gravity Forms answers. The script stays inline because it needs the ajax URL and storage base.
 *
 * Moved here unchanged from xfusion_plugin.php.
 *
 * @package XFusion
 */

defined('ABSPATH') || exit;

function company_detect()
{
    $ajax_url = admin_url('admin-ajax.php');

    // Laravel serves the logos from admin.<main site host>/storage/. On a company subdomain the
    // current host is <company>.<base>, so "admin." + current host would be a host that does not
    // exist (broken logo); take the main site's host instead. '' = keep the old browser-side rule.
    $storage_base = '';
    if (function_exists('xfusion_tenant_on_company_host') && xfusion_tenant_on_company_host()) {
        $storage_base = xfusion_tenant_scheme() . '://admin.' . xfusion_tenant_main_host() . '/storage/';
    }
    ?>
    <script src="https://ajax.googleapis.com/ajax/libs/jquery/3.7.1/jquery.min.js"></script>
    <script>
(function ($) {
    'use strict';

    /** URL admin-ajax (satu sumber kebenaran; hindari path hardcode). */
    var XFUSION_AJAX_URL = <?php echo wp_json_encode($ajax_url); ?>;

    /** Base URL untuk mengganti prefix path storage logo/qrcode dari Laravel. */
    var BASE_STORAGE = <?php echo wp_json_encode($storage_base); ?> || (window.location.protocol + '//admin.' + window.location.host + '/storage/');

    /** Dibutuhkan shortcode LearnDash / markup lain â€” tetap global. */
    window.openWindowXfusion = function (href) {
        window.open(href, '_blank', 'noopener,noreferrer');
    };

    function getUrlParameter(name) {
        var params = new URLSearchParams(window.location.search);
        if (!params.has(name)) {
            return false;
        }
        var raw = params.get(name);
        return raw === '' || raw === null ? true : decodeURIComponent(raw);
    }

    function addQueryParam(key, value) {
        var url = new URL(window.location.href);
        url.searchParams.set(key, String(value));
        window.history.pushState({}, '', url.toString());
    }

    function moveCloseButton() {
        var closeButton = document.querySelector('#container-revitlize-center .btn-close');
        var container = document.querySelector('#container-revitlize-center');
        if (!closeButton || !container) {
            return;
        }
        var prevDiv = container.previousElementSibling;
        if (!prevDiv || prevDiv.nodeType !== 1) {
            return;
        }
        prevDiv.appendChild(closeButton);
        if (!document.querySelector('#custom-close-css')) {
            var style = document.createElement('style');
            style.id = 'custom-close-css';
            style.textContent = '.btn-close{display:block!important;margin:10px 0!important;}';
            document.head.appendChild(style);
        }
    }

    /**
     * Pasang tombol "Close tab" di container revitalize (satu implementasi, dipakai berulang).
     */
    function appendCloseTabButton(container) {
        if (!container) {
            return null;
        }
        var existing = container.querySelector('.btn-close');
        if (existing) {
            return existing;
        }
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'btn-close';
        btn.textContent = 'Close tab';
        btn.style.display = 'block';
        btn.style.marginTop = '10px';
        btn.addEventListener('click', function () {
            window.close();
        });
        container.appendChild(btn);
        return btn;
    }

    var DEFAULT_LOGO = 'https://xperiencefusion.com/wp-content/uploads/2025/08/XFUSION_Transparent.png';

    /** Laravel stores "public/photos/x.png"; turn any stored form into a loadable absolute URL ('' if none). */
    function storageUrl(path) {
        var p = String(path === null || path === undefined ? '' : path).trim();
        if (p === '') {
            return '';
        }
        if (/^https?:\/\//i.test(p)) {
            return p;
        }
        if (p.indexOf('public/') === 0) {
            return BASE_STORAGE + p.slice(7);
        }
        if (p.indexOf('storage/') === 0) {
            return BASE_STORAGE + p.slice(8);
        }
        return BASE_STORAGE + p.replace(/^\/+/, '');
    }

    /**
     * Point an <img> at a new picture. WordPress adds srcset/sizes and lazy-load attributes
     * that make the browser ignore a changed src, so they are cleared; if the new picture
     * fails to load, onFail gets the element (no broken-image icon is left on the page).
     */
    function setImage(img, url, onFail) {
        if (!img) {
            return;
        }
        ['srcset', 'sizes', 'data-src', 'data-srcset', 'data-lazy-src'].forEach(function (attr) {
            img.removeAttribute(attr);
        });
        img.loading = 'eager';
        img.onerror = function () {
            img.onerror = null;
            onFail(img);
        };
        img.src = url;
    }

    function useDefaultLogo(img) {
        img.removeAttribute('srcset');
        img.src = DEFAULT_LOGO;
    }

    function syncCompanyBranding(data) {
        var logoUrl = storageUrl(data.logo_url);
        var logoImg = document.querySelector('.wp-image-11067') || document.querySelector('#company-logo > div > a > img');

        if (logoUrl === '') {
            if (logoImg) {
                useDefaultLogo(logoImg);
            }
            return;
        }

        setImage(logoImg, logoUrl, useDefaultLogo);

        var qrImg = document.querySelector('.wp-image-1124');
        if (qrImg) {
            var qrUrl = storageUrl(data.qrcode_url);
            if (qrUrl === '') {
                qrImg.style.display = 'none';
            } else {
                setImage(qrImg, qrUrl, function (img) { img.style.display = 'none'; });
            }
        }

        var companyLogoLink = document.querySelector('#company-logo > div > a');
        if (companyLogoLink) {
            companyLogoLink.href = data.company_url ? data.company_url : '#';
        }
    }

    /**
     * Mode btn-close=true: sesuaikan tombol Prev / Next / Close sesuai tools (repeat entry).
     */
    function applyBtnCloseToolbarLayout(data) {
        var tools = data.tools;
        var btnCloseParam = getUrlParameter('btn-close');
        if (btnCloseParam !== 'true') {
            return;
        }

        if (tools == 1) {
            var buttonSubmit99 = document.querySelector('.gform_button');
            var buttonSubmit3 = document.querySelector('#btn-prev-revitalize');
            if (buttonSubmit3 && buttonSubmit99) {
                var replaceBtn = document.createElement('button');
                replaceBtn.type = 'button';
                replaceBtn.className = 'btn-close';
                replaceBtn.textContent = 'Close tab';
                replaceBtn.style.display = 'block';
                replaceBtn.style.marginTop = '10px';
                replaceBtn.addEventListener('click', function () {
                    window.close();
                });
                buttonSubmit3.parentNode.replaceChild(replaceBtn, buttonSubmit3);
            } else {
                var forms = document.querySelector('#container-revitlize-center');
                var btnCloseEl = document.querySelector('.btn-close');
                if (forms && !btnCloseEl) {
                    var prevAgain = document.querySelector('#btn-prev-revitalize');
                    if (prevAgain) {
                        prevAgain.remove();
                    }
                    appendCloseTabButton(forms);
                }
            }
            if (buttonSubmit99) {
                moveCloseButton();
            }
            var buttonSubmit4 = document.querySelector('#btn-next-revitalize');
            if (buttonSubmit4) {
                buttonSubmit4.remove();
            }
        } else {
            var bs99 = document.querySelector('.gform_button');
            var bs3 = document.querySelector('#btn-prev-revitalize');
            if (bs3) {
                bs3.remove();
            }
            var bs4 = document.querySelector('#btn-next-revitalize');
            if (bs4) {
                bs4.remove();
            }
            var formsBlock = document.querySelector('#container-revitlize-center');
            var btnCloseGlobal = document.querySelector('.btn-close');
            if (formsBlock && !btnCloseGlobal) {
                var prevDup = document.querySelector('#btn-prev-revitalize');
                if (prevDup) {
                    prevDup.remove();
                }
                appendCloseTabButton(formsBlock);
            }
            if (bs99) {
                moveCloseButton();
            }
        }
    }

    /**
     * Ambil data entry GF via AJAX, isi field readonly + opsi ganti tombol submit jadi link "Return to menu".
     */
    function prefillGravityForm(formId, nextUrl, tools) {
        var formIdNum = parseInt(formId, 10);
        if (!formIdNum || formIdNum < 1) {
            return;
        }
        $.ajax({
            url: XFUSION_AJAX_URL,
            type: 'GET',
            dataType: 'json',
            data: {
                action: 'get_form_data_gform',
                form_id: formIdNum,
                order_id: getUrlParameter('dataId'),
            },
            success: function (response) {
                if (!response || !response.data || !response.data[0]) {
                    return;
                }
                var row = response.data[0];
                var attempts = 0;
                /** GF sering render setelah get_company_info selesai â€” tunggu wrapper/input ada. */
                function applyPrefillWhenDomReady() {
                    attempts += 1;
                    var wrap = document.getElementById('gform_wrapper_' + formIdNum);
                    var ready = wrap && wrap.querySelector('[name^="input_"]');
                    if (!ready && attempts < 50) {
                        window.setTimeout(applyPrefillWhenDomReady, 100);
                        return;
                    }

                if (getUrlParameter('btn-close') == 'true' && tools && row) {
                    var submitRm = document.querySelector('.gform_button');
                    if (submitRm) {
                        submitRm.remove();
                    }
                }

                if (getUrlParameter('btn-close') == 'true') {
                    var container = document.getElementById('container-revitlize-center');
                    var existingClose = document.querySelector('.btn-close');
                    if (container) {
                        if (existingClose) {
                            container.appendChild(existingClose);
                        } else {
                            appendCloseTabButton(container);
                        }
                    }
                }

                if (nextUrl && getUrlParameter('btn-close') != 'true') {
                    var buttonSubmit = document.querySelector('.gform_button');
                    if (buttonSubmit) {
                        var newLink = document.createElement('a');
                        newLink.href = nextUrl;
                        newLink.className = buttonSubmit.className + ' btn-close';
                        newLink.style.cssText = buttonSubmit.style.cssText + '; text-align: center; position:static';

                        var val = buttonSubmit.value;
                        if (val === '' || val === undefined || val === 'Next Lesson' || val === 'Done' || val === 'Submit' || val === 'Complete Session') {
                            newLink.textContent = 'Return to menu';
                            var g13 = document.querySelector('#gform_submit_button_13');
                            if (g13) {
                                g13.remove();
                            }
                        } else if (val === 'Mark as Complete') {
                            newLink.textContent = 'Return to Menu';
                        } else {
                            newLink.textContent = val;
                        }

                        if (buttonSubmit.id) {
                            newLink.id = buttonSubmit.id;
                        }

                        var wrap = document.getElementById('container-revitlize-center');
                        buttonSubmit.parentNode.replaceChild(newLink, buttonSubmit);
                        if (newLink && wrap) {
                            wrap.appendChild(newLink);
                            var btnPrev = document.getElementById('btn-prev-revitalize');
                            if (btnPrev) {
                                btnPrev.remove();
                            }
                        }
                    }

                    var markComplete = document.querySelector('.mark-as-complete');
                    if (markComplete) {
                        var link2 = document.createElement('a');
                        link2.href = nextUrl;
                        link2.className = markComplete.className;
                        link2.style.cssText = markComplete.style.cssText;
                        link2.style.color = 'white';
                        link2.style.textTransform = 'none';
                        if (markComplete.textContent === '') {
                            link2.textContent = 'Next Lesson';
                        } else if (markComplete.textContent === 'Mark as Complete') {
                            link2.textContent = 'Return to Menu';
                        } else {
                            link2.textContent = markComplete.textContent;
                        }
                        if (markComplete.id) {
                            link2.id = markComplete.id;
                        }
                        markComplete.parentNode.replaceChild(link2, markComplete);
                    }
                }

                if (getUrlParameter('btn-close') == 'true') {
                    var mc = document.querySelector('.mark-as-complete');
                    if (mc) {
                        var closeBtn = document.createElement('button');
                        closeBtn.type = 'button';
                        closeBtn.className = mc.className;
                        closeBtn.textContent = 'Close tab';
                        closeBtn.style.display = 'block';
                        closeBtn.style.marginTop = '10px';
                        closeBtn.addEventListener('click', function () {
                            window.close();
                        });
                        mc.parentNode.replaceChild(closeBtn, mc);
                    }
                }

                Object.keys(row).forEach(function (key) {
                    if (!row.hasOwnProperty(key)) {
                        return;
                    }
                    if (isNaN(key)) {
                        return;
                    }
                    var inputs = document.getElementsByName('input_' + key);
                    if (!inputs || !inputs[0]) {
                        return;
                    }
                    var el = inputs[0];

                    if (el.type === 'radio') {
                        document.querySelectorAll('input[name="' + 'input_' + key + '"]').forEach(function (radio) {
                            radio.disabled = true;
                        });
                        var chosen = document.querySelector('input[name="' + 'input_' + key + '"][value="' + row[key] + '"]');
                        if (chosen) {
                            chosen.checked = true;
                            chosen.disabled = false;
                        }
                    } else if (key % 1 !== 0) {
                        if (row[key] !== '') {
                            el.checked = true;
                        }
                        el.disabled = true;
                        el.dispatchEvent(new Event('change', { bubbles: true }));
                    } else if (el.type === 'file') {
                        var downloadBtn = document.createElement('a');
                        downloadBtn.textContent = 'Download file';
                        downloadBtn.className = 'previous-lesson-button';
                        downloadBtn.style.marginTop = '10px';
                        downloadBtn.style.padding = '10px';
                        downloadBtn.href = row[key];
                        downloadBtn.target = '_blank';
                        el.parentNode.insertBefore(downloadBtn, el.nextSibling);
                    } else {
                        el.value = row[key];
                        el.dispatchEvent(new Event('change', { bubbles: true }));
                        el.dispatchEvent(new Event('input', { bubbles: true }));
                        el.dispatchEvent(new Event('change', { bubbles: true }));
                    }

                    el.disabled = true;
                    el.readOnly = true;
                });
                }
                applyPrefillWhenDomReady();
            },
        });
    }

    $(document).on('gform_confirmation_loaded', function () {
        $('.btn-close').appendTo('#container-revitlize-center');
        $('#btn-prev-revitalize').appendTo('#container-revitlize-center');
    });

    (function movePrevRevitalizeWhenNoSubmit() {
        var submitBtn = document.querySelector('.gform_button');
        var prevBtn = document.querySelector('#btn-prev-revitalize');
        var container = document.querySelector('#container-revitlize-center');
        if (prevBtn && !submitBtn && container) {
            container.appendChild(prevBtn);
            moveCloseButton();
        }
    })();

    document.addEventListener('DOMContentLoaded', function () {
        $.ajax({
            url: XFUSION_AJAX_URL,
            type: 'POST',
            dataType: 'json',
            data: {
                action: 'get_company_info',
                url: window.location.href.split('?')[0],
                param: window.location.href.split('?')[1],
            },
            success: function (response) {
                if (!response || !response.data) {
                    return;
                }
                var d = response.data;
                var tools = d.tools ?? 0;

                if (d.status === 'setId') {
                    addQueryParam('dataId', d.dataId);
                    if (d.form_id) {
                        prefillGravityForm(d.form_id, d.url_next, tools);
                    }
                }
                if (d.status === 'return') {
                    addQueryParam('dataId', d.dataId);
                    prefillGravityForm(d.form_id, d.url_next, tools);
                }
                if (d.status === 'redirect') {
                    alert(d.message);
                    if (getUrlParameter('btn-close') == 'true') {
                        window.close();
                    } else {
                        window.location.replace(d.url);
                    }
                }

                syncCompanyBranding(d);
                applyBtnCloseToolbarLayout(d);

                if (getUrlParameter('dataId')) {
                    prefillGravityForm(d.form_id, d.url_next, tools);
                    if (getUrlParameter('btn-close') === 'true') {
                        document.querySelectorAll('.gform_button').forEach(function (btn) {
                            btn.remove();
                        });
                    }
                }
            },
        });
    });
})(jQuery);
    </script>
    <?php
}

add_action("wp_head", "company_detect");
