//======================================================Price Format==============//
function wbtm_price_format(price) {
    if (typeof price === 'string') {
        price = Number(price);
    }
    price = price.toFixed(wbtm_num_of_decimal);
    let total_part = price.toString().split(".");
    total_part[0] = total_part[0].replace(/\B(?=(\d{3})+(?!\d))/g, wbtm_currency_thousands_separator);
    price = total_part.join(wbtm_currency_decimal);
    let price_text = '';
    if (wbtm_currency_position === 'right') {
        price_text = price + wbtm_currency_symbol;
    } else if (wbtm_currency_position === 'right_space') {
        price_text = price + '&nbsp;' + wbtm_currency_symbol;
    } else if (wbtm_currency_position === 'left') {
        price_text = wbtm_currency_symbol + price;
    } else {
        price_text = wbtm_currency_symbol + '&nbsp;' + price;
    }
    return price_text;
}
//=======================================================Loader==============//
function wbtm_loader(target) {
    if (target.find('div[class*="wbtm_loader"]').length < 1) {
        target.addClass('pRelative').append('<div class="wbtm_loader"><span class="fas fa-spinner fa-pulse"></span></div>');
    }
}
function wbtm_loader_xs(target) {
    if (target.find('div[class*="wbtm_loader"]').length < 1) {
        target.addClass('pRelative').append('<div class="wbtm_loader_xs"><span class="fas fa-spinner fa-pulse"></span></div>');
    }
}
function wbtm_loaderBody() {
    let body = jQuery('body');
    if (body.find('div[class*="wbtm_loader"]').length < 1) {
        body.addClass('noScroll').append('<div class="wbtm_loader pFixed"><span class="fas fa-spinner fa-pulse"></span></div>');
    }
}
function wbtm_loaderBody_xs() {
    let body = jQuery('body');
    if (body.find('div[class*="wbtm_loader"]').length < 1) {
        body.addClass('noScroll').append('<div class="wbtm_loader_xs pFixed"><span class="fas fa-spinner fa-pulse"></span></div>');
    }
}
function wbtm_loader_circle(target) {
    if (target.find('div[class*="wbtm_loader"]').length < 1) {
        target.addClass('pRelative').append('<div class="wbtm_loader border_spin_loader"><span class="circle"></span></div>');
    }
}
function wbtm_loader_xs_circle(target) {
    if (target.find('div[class*="wbtm_loader"]').length < 1) {
        target.addClass('pRelative').append('<div class="wbtm_loader_xs border_spin_loader"><span class="circle"></span></div>');
    }
}
function wbtm_loaderRemove(target = jQuery('body')) {
    target.removeClass('noScroll');
    target.removeClass('pRelative').find('div[class*="wbtm_loader"]').remove();
}
function wbtm_placeholderLoader(target) {
    target.addClass('wbtm_placeholderLoader');
}
function wbtm_placeholderLoaderRemove(target) {
    target.each(function () {
        target.removeClass('wbtm_placeholderLoader');
    })
}
//======================================================Page Scroll==============//
function wbtm_pageScrollTo(target) {
    jQuery('html, body').animate({
        scrollTop: target.offset().top -= 150
    }, 1000);
}
//====================================================Load Date picker==============//
function wbtm_load_date_picker(parent = jQuery('.wbtm_style')) {
    // Unified Date Picker Initialization
    parent.find(".date_type, .date_type_without_year").each(function () {
        // Reset existing datepicker instances
        jQuery(this).removeClass('hasDatepicker').attr('id', '').removeData('datepicker').unbind();
    }).promise().done(function () {
        // Apply new datepicker settings
        parent.find(".date_type, .date_type_without_year").datepicker({
            dateFormat: wbtm_date_format, // Ensure this includes the year, e.g., 'yy-mm-dd'
            autoSize: true,
            changeMonth: true,
            changeYear: true,
            onSelect: function (dateString, data) {
                // Construct full date (YYYY-MM-DD)
                const year = data.selectedYear || new Date().getFullYear();
                const month = ('0' + (parseInt(data.selectedMonth) + 1)).slice(-2);
                const day = ('0' + parseInt(data.selectedDay)).slice(-2);
                const fullDate = `${year}-${month}-${day}`;
                jQuery(this)
                    .closest('label')
                    .find('input[type="hidden"]')
                    .val(fullDate)
                    .trigger('change');
            },
        });
    });
}
//========================================================Alert==============//
function wbtm_alert($this, attr = 'alert') {
    alert($this.data(attr));
}
function wbtm_toast(message, type = 'error') {
    let body = jQuery('body');
    let toast = body.find('#wbtm_global_toast');
    if (toast.length < 1) {
        body.append('<div id="wbtm_global_toast" role="status" aria-live="polite"></div>');
        toast = body.find('#wbtm_global_toast');
    }

    toast.stop(true, true).removeClass('wbtm_toast_error wbtm_toast_success').addClass('wbtm_toast_' + type).text(message).css({
        position: 'fixed',
        top: '24px',
        right: '24px',
        'max-width': '360px',
        padding: '14px 18px',
        'border-radius': '8px',
        'background-color': type === 'success' ? '#0f9d58' : '#d93025',
        color: '#fff',
        'font-size': '14px',
        'font-weight': '600',
        'line-height': '1.4',
        'box-shadow': '0 12px 30px rgba(0,0,0,0.18)',
        'z-index': '999999',
        display: 'none'
    }).fadeIn(200).delay(2200).fadeOut(300);
}
//=====================================================Load initial=================//
(function ($) {
    "use strict";
    $(document).ready(function () {
        wbtm_load_date_picker();
        // Only real <select> fields: Select2 reads data-* options such as dropdown-parent and
        // hands them to jQuery, and post content can put data-* on any element it allows.
        $('select.wbtm_select2').not('.select2-hidden-accessible').select2({});
    });
}(jQuery));
//====================================================================Load Bg Image=================//
function wbtm_loadBgImage() {
    jQuery('body').find('.wbtm_style [data-bg-image]').each(function () {
    // jQuery('body').find('.wbtm_style [data-bg-image]:visible').each(function () {
        let target = jQuery(this);
        let width = target.outerWidth();
        let height = target.outerHeight();
        if (target.css('background-image') === 'none' || width === 0 || height === 0) {
            let bg_url = target.data('bg-image');
            if (!bg_url || bg_url.width === 0 || bg_url.width === 'undefined') {
                bg_url = wbtm_empty_image_url;
            }
            wbtm_resize_bg_image_area(target, bg_url);
            target.css('background-image', 'url("' + bg_url + '")').promise().done(function () {
                wbtm_loaderRemove(jQuery(this));
            });
        }
    });
    return true;
}
function wbtm_resize_bg_image_area(target, bg_url) {
    let tmpImg = new Image();
    tmpImg.src = bg_url;
    jQuery(tmpImg).one('load', function () {
        let imgWidth = tmpImg.width;
        let imgHeight = tmpImg.height;
        let height = target.outerWidth() * imgHeight / imgWidth;
        target.css({"min-height": height});
    });
}
(function ($) {
    let bg_image_load = false;
    $(document).ready(function () {
        $('body').find('.wbtm_style [data-bg-image]').each(function () {
            wbtm_loader($(this));
        });
        $(window).on('load', function () {
            load_initial();
        });
        if (!bg_image_load) {
            load_initial();
            $(document).scroll(function () {
                load_initial();
            });
        }
    });
    $(document).on('click', '.wbtm_style [data-href]', function () {
        let href = wbtm_safe_url($(this).data('href'));
        if (href) {
            window.location.href = href;
        }
    });
    $(window).on('load , resize', function () {
        $('body').find('.wbtm_style [data-bg-image]:visible').each(function () {
            let target = $(this);
            let bg_url = target.data('bg-image');
            if (!bg_url || bg_url.width === 0 || bg_url.width === 'undefined') {
                bg_url = wbtm_empty_image_url;
            }
            wbtm_resize_bg_image_area(target, bg_url);
        });
    });
    function load_initial() {
        if (!bg_image_load) {
            if (wbtm_loadBgImage()) {
                bg_image_load = true;
                wbtm_placeholderLoaderRemove($('.wbtm_style.wbtm_placeholderLoader'))
            }
        }
    }
}(jQuery));
//=============================================================================Change icon and text=================//
function wbtm_content_icon_change(currentTarget) {
    let openIcon = currentTarget.data('open-icon');
    let closeIcon = currentTarget.data('close-icon');
    if (openIcon || closeIcon) {
        currentTarget.find('[data-icon]').toggleClass(closeIcon).toggleClass(openIcon);
    }
}
// Elements inside .wbtm_style and their data-* attributes can also come from post content,
// and WordPress keeps encoded markup inside data-* values. Treat every value as plain text:
// never pass one to .html() or $(), and only follow http(s) links.
function wbtm_safe_url(href) {
    try {
        let url = href ? new URL(String(href), document.baseURI) : null;
        return url && (url.protocol === 'http:' || url.protocol === 'https:') ? url.href : '';
    } catch (e) {
        return '';
    }
}
function wbtm_selector_scope(selector) {
    if (typeof selector !== 'string' || !selector) {
        return jQuery();
    }
    try {
        return jQuery(document).find(selector);
    } catch (e) {
        return jQuery();
    }
}
function wbtm_content_text_change(currentTarget) {
    let openText = currentTarget.data('open-text');
    openText = openText ? openText.toString() : '';
    let closeText = currentTarget.data('close-text');
    closeText = closeText ? closeText.toString() : '';
    if (openText || closeText) {
        let target = currentTarget.find('[data-text]');
        // The saved open label lives in jQuery's internal store (jQuery.data), which never
        // falls back to a data-wbtm-open-html attribute the way .data() does.
        let target_el = target.get(0);
        // Compare the visible text, not the HTML: a label that carries an icon
        // ("Book Seat <i class=...>") never equals the plain data-open-text, so
        // the label ran one click behind the toggle and lost its icon. The open
        // label's original HTML is kept so the icon comes back on close.
        if (target.text().trim() === openText.trim()) {
            if (target_el && jQuery.data(target_el, 'wbtm-open-html') === undefined) {
                jQuery.data(target_el, 'wbtm-open-html', target.html());
            }
            target.text(closeText);
        } else {
            let openHtml = target_el ? jQuery.data(target_el, 'wbtm-open-html') : undefined;
            if (openHtml !== undefined) {
                target.html(openHtml);
            } else {
                target.text(openText);
            }
        }
    }
}
function wbtm_content_class_change(currentTarget) {
    let clsName = currentTarget.data('add-class');
    if (clsName) {
        if (currentTarget.find('[data-class]').length > 0) {
            currentTarget.find('[data-class]').toggleClass(clsName);
        } else {
            currentTarget.toggleClass(clsName);
        }
    }
}
function wbtm_content_input_value_change(currentTarget) {
    currentTarget.find('[data-value]').each(function () {
        let value = jQuery(this).val();
        if (value) {
            jQuery(this).val('');
        } else {
            jQuery(this).val(jQuery(this).data('value'));
        }
        jQuery(this).trigger('change');
    });
}
function wbtm_all_content_change($this) {
    wbtm_loadBgImage();
    wbtm_content_class_change($this);
    wbtm_content_icon_change($this);
    wbtm_content_text_change($this);
    wbtm_content_input_value_change($this);
}
(function ($) {
    "use strict";
    $(document).on('click', '.wbtm_load_more_text_area [data-read]', function (e) {
        e.stopPropagation();
        let parent = $(this).closest('.wbtm_load_more_text_area');
        let open_text = parent.find('[data-read-open]').html();
        let close_text = parent.find('[data-read-close]').html();
        parent.find('[data-read-close]').html(open_text);
        parent.find('[data-read-open]').html(close_text);
        wbtm_content_text_change($(this));
    });
    $(document).on('click', ' .wbtm_style [data-all-change]', function () {
        wbtm_all_content_change($(this));
    });
    $(document).on('click', ' .wbtm_style [data-icon-change]', function () {
        wbtm_content_icon_change($(this));
    });
    $(document).on('click', ' .wbtm_style [data-text-change]', function () {
        wbtm_content_text_change($(this));
    });
    $(document).on('click', ' .wbtm_style [data-class-change]', function () {
        wbtm_content_class_change($(this));
    });
    $(document).on('click', ' .wbtm_style [data-value-change]', function () {
        wbtm_content_input_value_change($(this));
    });
    $(document).on('keyup change', '.wbtm_style [data-input-text]', function () {
        let input_value = $(this).val();
        let input_id = $(this).data('input-text');
        $(" .wbtm_style [data-input-change='" + input_id + "']").each(function () {
            $(this).text(input_value);
        });
    });
    $(document).on('keyup change', '.wbtm_style [data-target-same-input]', function () {
        let input_value = $(this).val();
        let input_id = $(this).data('target-same-input');
        $(" .wbtm_style [data-same-input='" + input_id + "']").each(function () {
            $(this).val(input_value);
        });
    });
}(jQuery));
//==============================================================================Qty inc dec================//
(function ($) {
    "use strict";
    $(document).on("click", "div.wbtm_style .decQty ,div.wbtm_style .incQty", function () {
        let current = $(this);
        let target = current.closest('.qtyIncDec').find('input');
        let currentValue = parseInt(target.val());
        let value = current.hasClass('incQty') ? (currentValue + 1) : ((currentValue - 1) > 0 ? (currentValue - 1) : 0);
        let min = parseInt(target.attr('min'));
        let max = parseInt(target.attr('max'));
        target.parents('.qtyIncDec').find('.incQty , .decQty').removeClass('mpDisabled');
        if (value < min || isNaN(value) || value === 0) {
            value = min;
            target.parents('.qtyIncDec').find('.decQty').addClass('mpDisabled');
        }
        if (value > max) {
            value = max;
            target.parents('.qtyIncDec').find('.incQty').addClass('mpDisabled');
        }
        target.val(value).trigger('change').trigger('input');
    });
}(jQuery));
//==============================================================================Input use as select================//
(function ($) {
    "use strict";
    $(document).on("click", "div.wbtm_style .wbtm_input_select .wbtm_input_select_list li", function (e) {
        e.preventDefault();
        let current = $(this);
        let parent = $(this).closest('.wbtm_input_select');
        let value = current.data('value');
        let text = current.html();
        parent.find('.wbtm_input_select_list').slideUp(250);
        if (parent.find('input[type="hidden"]').length > 0) {
            parent.find('input.formControl').val(text);
            parent.find('input[type="hidden"]').val(value).trigger('mp_change');
        } else {
            parent.find('input.formControl').val(value).trigger('mp_change');
        }
    });
    $(document).on({
        keyup: function () {
            let input = $(this).val().toLowerCase();
            $(this).closest('.wbtm_input_select').find('.wbtm_input_select_list li').each(function () {
                let input_length = input.length;
                $(this).toggle($(this).attr('data-value').toLowerCase().substring(0, input_length) === input);
            });
            $(this).closest('.wbtm_input_select').find('.wbtm_input_select_list').slideDown(200);
        },
        click: function () {
            $('body').find('.wbtm_input_select .wbtm_input_select_list').slideUp(250);
            let input = $(this).val().toLowerCase();
            $(this).closest('.wbtm_input_select').find('.wbtm_input_select_list li').each(function () {
                let data = $(this).attr('data-value').toLowerCase();
                if (!input || input === data) {
                    $(this).slideDown('fast');
                }
            });
            $(this).closest('.wbtm_input_select').find('.wbtm_input_select_list').slideDown(250);
        }
    }, 'div.wbtm_style .wbtm_input_select input.formControl');
}(jQuery));
//============================================================================Sticky================//
function wbtm_sticky_management() {
    if (jQuery('.wbtm_style .wbtm_sticky_area').length > 0) {
        window.onscroll = function () {
            jQuery('.wbtm_style .wbtm_sticky_area').each(function () {
                let body_width = jQuery('body').outerWidth();
                let scroll_top = jQuery(window).scrollTop();
                let current = jQuery(this);
                let target_scroll = current.find('.wbtm_sticky_on_scroll');
                let content_top = current.parent().offset().top;
                let parent = current.closest('.mp_sticky_section');
                let depend_height = parent.find('.wbtm_sticky_depend_area').innerHeight();
                let content_height = depend_height - Math.max(scroll_top - content_top, 0) - (target_scroll.offset().top - current.offset().top) - 100;
                if (body_width > 800 && scroll_top + 100 >= content_top) {
                    target_scroll.css('max-height', content_height);
                    if (!current.hasClass('wbtm_sticky')) {
                        current.addClass('wbtm_sticky').css('top', 100);
                    }
                } else {
                    target_scroll.css('max-height', content_height + 100);
                    current.removeClass('wbtm_sticky');
                }
            });
        };
    }
}
(function ($) {
    "use strict";
    $(document).ready(function () {
        wbtm_sticky_management();
    });
}(jQuery));
//============================================================================Tabs================//
(function ($) {
    "use strict";
    function active_next_tab(parent, targetTab) {
        parent.height(parent.height());
        let tabsContent = parent.find('.tabsContentNext:first');
        let target_tabContent = tabsContent.children('[data-tabs-next="' + targetTab + '"]');
        let index = target_tabContent.index() + 1;
        let num_of_tab = parent.find('.tabListsNext:first').children('[data-tabs-target-next]').length;
        let i = 1;
        for (i; i <= num_of_tab; i++) {
            let target_tab = parent.find('.tabListsNext:first').children('[data-tabs-target-next]:nth-child(' + i + ')');
            if (i <= index) {
                target_tab.addClass('active');
            } else {
                target_tab.removeClass('active');
            }
            if (i === index - 1) {
                wbtm_all_content_change(target_tab);
            }
        }
        if (index < 2 && num_of_tab > index) {
            parent.find('.nextTab_next').slideDown('fast');
            parent.find('.nextTab_prev').slideUp('fast');
        } else if (num_of_tab === index) {
            parent.find('.nextTab_next').slideUp('fast');
            parent.find('.nextTab_prev').slideDown('fast');
        } else {
            parent.find('.nextTab_next').slideDown('fast');
            parent.find('.nextTab_prev').slideDown('fast');
        }
        target_tabContent.slideDown(350);
        tabsContent.children('[data-tabs-next].active').slideUp(350).removeClass('active').promise().done(function () {
            target_tabContent.addClass('active').promise().done(function () {
                wbtm_pageScrollTo(tabsContent);
                parent.height('auto').promise().done(function () {
                    wbtm_loadBgImage();
                    wbtm_sticky_management();
                    wbtm_loaderRemove(parent);
                });
            });
        });
    }
    $(document).on('click', '.wbtm_style .wbtm_tab_next .nextTab_prev_link', function () {
        let parent = $(this).closest('.wbtm_tab_next');
        if (parent.find('[data-tabs-target-next].active').length > 1) {
            parent.find('.nextTab_prev').trigger('click');
        }
    });
    $(document).on('click', '.wbtm_style .wbtm_tab_next .nextTab_next', function () {
        let parent = $(this).closest('.wbtm_tab_next');
        let target = parent.find('.tabListsNext:first');
        let num_of_tab = target.children('[data-tabs-target-next].active').length + 1;
        let targetTab = target.children('[data-tabs-target-next]:nth-child(' + num_of_tab + ')').data('tabs-target-next');
        active_next_tab(parent, targetTab);
    });
    $(document).on('click', '.wbtm_style .wbtm_tab_next .nextTab_prev', function () {
        let parent = $(this).closest('.wbtm_tab_next');
        let target = parent.find('.tabListsNext:first');
        let num_of_tab = target.children('[data-tabs-target-next].active').length - 1;
        let targetTab = target.children('[data-tabs-target-next]:nth-child(' + num_of_tab + ')').data('tabs-target-next');
        active_next_tab(parent, targetTab);
    });
    $(document).ready(function () {
        $('.wbtm_style .wbtm_tabs').each(function () {
            let tabLists = $(this).find('.tabLists:first');
            let activeTab = tabLists.find('[data-tabs-target].active');
            let targetTab = activeTab.length > 0 ? activeTab : tabLists.find('[data-tabs-target]').first();
            targetTab.trigger('click');
        });
        $('.wbtm_style .wbtm_tab_next').each(function () {
            let parent = $(this);
            if (parent.find('[data-tabs-target-next].active').length < 1) {
                wbtm_loader(parent);
                let tabLists = parent.find('.tabListsNext:first');
                let targetTab = tabLists.find('[data-tabs-target-next]').first().data('tabs-target-next')
                active_next_tab(parent, targetTab);
            }
        });
    });
    $(document).on('click', '.wbtm_style [data-tabs-target]', function () {
        if (!$(this).hasClass('active')) {
            let tabsTarget = $(this).data('tabs-target');
            let parent = $(this).closest('.wbtm_tabs');
            parent.height(parent.height());
            let tabLists = $(this).closest('.tabLists');
            let tabsContent = parent.find('.tabsContent:first');
            tabLists.find('[data-tabs-target].active').each(function () {
                $(this).removeClass('active').promise().done(function () {
                    wbtm_all_content_change($(this))
                });
            });
            $(this).addClass('active').promise().done(function () {
                wbtm_all_content_change($(this))
            });
            tabsContent.children('[data-tabs="' + tabsTarget + '"]').slideDown(350);
            tabsContent.children('[data-tabs].active').slideUp(350).removeClass('active').promise().done(function () {
                tabsContent.children('[data-tabs="' + tabsTarget + '"]').addClass('active').promise().done(function () {
                    //wbtm_loaderRemove(tabsContent);
                    wbtm_loadBgImage();
                    parent.height('auto');
                });
            });
        }
    });
}(jQuery));
//======================================================================Collapse=================//
(function ($) {
    "use strict";
    $(document).on('click', '.wbtm_style [data-collapse-target]', function () {
        let currentTarget = $(this);
        let target_id = currentTarget.data('collapse-target');
        let close_id = currentTarget.data('close-target');
        let target = $('.wbtm_style [data-collapse="' + target_id + '"]');
        if (target_close(close_id, target_id) && collapse_close_inside(currentTarget) && target_collapse(target, currentTarget)) {
            wbtm_all_content_change(currentTarget);
        }
    });
    $(document).on('change', '.wbtm_style select[data-collapse-target]', function () {
        let currentTarget = $(this);
        let value = currentTarget.val();
        currentTarget.find('option').each(function () {
            if ($(this).attr('data-option-target-multi')) {
                let target_ids = $(this).data('option-target-multi');
                target_ids = target_ids.toString().split(" ");
                target_ids.forEach(function (target_id) {
                    let target = $('[data-collapse="' + target_id + '"]');
                    target.slideUp(350).removeClass('mActive');
                });
            } else {
                let target_id = $(this).data('option-target');
                let target = $('[data-collapse="' + target_id + '"]');
                target.slideUp('fast').removeClass('mActive');
            }
        }).promise().done(function () {
            currentTarget.find('option').each(function () {
                let current_value = $(this).val();
                if (current_value === value) {
                    if ($(this).attr('data-option-target-multi')) {
                        let target_ids = $(this).data('option-target-multi');
                        target_ids = target_ids.toString().split(" ");
                        target_ids.forEach(function (target_id) {
                            let target = $('[data-collapse="' + target_id + '"]');
                            target.slideDown(350).removeClass('mActive');
                        });
                    } else {
                        let target_id = $(this).data('option-target');
                        let target = $('[data-collapse="' + target_id + '"]');
                        target.slideDown(350).removeClass('mActive');
                    }
                }
            });
        });
    });
    function target_close(close_id, target_id) {
        $('body').find('[data-close="' + close_id + '"]:not([data-collapse="' + target_id + '"])').slideUp(250);
        return true;
    }
    function target_collapse(target, $this) {
        if ($this.is('[type="radio"]')) {
            target.slideDown(250);
        } else {
            target.each(function () {
                $(this).slideToggle(250).toggleClass('mActive');
            });
        }
        return true;
    }
    function collapse_close_inside(currentTarget) {
        let parent_target_close = currentTarget.data('collapse-close-inside');
        if (parent_target_close) {
            wbtm_selector_scope(parent_target_close).find('[data-collapse]').each(function () {
                if ($(this).hasClass('mActive')) {
                    let collapse_id = $(this).data('collapse');
                    let target_collapse = $('[data-collapse-target="' + collapse_id + '"]');
                    if (collapse_id !== currentTarget.data('collapse-target')) {
                        $(this).slideUp(250).removeClass('mActive');
                        let clsName = target_collapse.data('add-class');
                        if (clsName) {
                            target_collapse.removeClass(clsName);
                        }
                        wbtm_content_text_change(target_collapse);
                        wbtm_content_icon_change(target_collapse);
                    }
                }
            })
        }
        return true;
    }
}(jQuery));
//=====================================================================Group Check box==========//
(function ($) {
    "use strict";
    $(document).on('click', '.wbtm_style .groupCheckBox .customCheckboxLabel', function () {
        let parent = $(this).closest('.groupCheckBox');
        let value = '';
        let separator = ',';
        parent.find(' input[type="checkbox"]').each(function () {
            if ($(this).is(":checked")) {
                let currentValue = $(this).attr('data-checked');
                value = value + (value ? separator : '') + currentValue;
            }
        }).promise().done(function () {
            parent.find('input[type="hidden"]').val(value);
        });
    });
    // radio
    $(document).on('click', '.wbtm_style [data-radio]', function () {
        let target = $(this).closest('label');
        let value = $(this).attr('data-radio');
        target.find('.customRadio').removeClass('active');
        $(this).addClass('active');
        target.find('input').val(value).trigger('change');
    });
    $(document).on('click', '.wbtm_style .groupRadioBox [data-group-radio]', function () {
        let parent = $(this).closest('.groupRadioBox');
        let $this = $(this);
        let value = $this.data('group-radio');
        parent.find('[data-group-radio]').each(function () {
            $(this).removeClass('active');
        }).promise().done(function () {
            $this.addClass('active');
            parent.find('input[type="text"]').val(value);
        });
    });
    //Group radio like checkbox
    $(document).on('click', '.wbtm_style .groupRadioCheck [data-radio-check]', function () {
        //e.stopPropagation();
        let parent = $(this).closest('.groupRadioCheck');
        let $this = $(this);
        if (!$this.hasClass('mpActive')) {
            let value = $this.data('radio-check');
            parent.find('.mpActive[data-radio-check]').each(function () {
                $(this).removeClass('mpActive');
                wbtm_all_content_change($(this));
            }).promise().done(function () {
                $this.addClass('mpActive');
                wbtm_all_content_change($this);
                parent.find('input[type="hidden"]').val(value).trigger('change');
            });
        }
    });
}(jQuery));
//=======================================================validation ==============//
function wbtm_check_required(input) {
    if (input.val() !== '') {
        input.removeClass('mpRequired');
        return true;
    } else {
        input.addClass('mpRequired');
        return false;
    }
}
(function ($) {
    "use strict";
    $(document).on('keyup change', '.wbtm_style .wbtm_number_validation', function () {
        let n = $(this).val();
        $(this).val(n.replace(/\D/g, ''));
        return true;
    });
    // Clean up on change only: while a number field holds "9." the browser reports "9",
    // and writing that back on every keyup deleted the decimal point (9.99 saved as 999).
    $(document).on('change', '.wbtm_style .wbtm_price_validation', function () {
        let n = $(this).val();
        $(this).val(n.replace(/[^\d.]/g, ''));
        return true;
    });
    $(document).on('keyup change', '.wbtm_style .wbtm_id_validation', function () {
        let n = $(this).val();
        $(this).val(n.replace(/[^\d_a-zA-Z]/g, ''));
        return true;
    });
    $(document).on('keyup change', '.wbtm_style .wbtm_name_validation', function () {
        let n = $(this).val();
        $(this).val(n.replace(/[@%'":;&_]/g, ''));
        return true;
    });
    $(document).on('keyup change', '.wbtm_style [required]', function () {
        wbtm_check_required($(this));
    });
}(jQuery));
//==========================================================pagination==========//
function wbtm_pagination_page_management(parent, pagination_page, total_item) {
    let per_page_item = parseInt(parent.find('input[name="pagination_per_page"]').val());
    let total_active_page = Math.floor(total_item / per_page_item) + ((total_item % per_page_item) > 0 ? 1 : 0);
    let page_limit_start = (pagination_page > 2) ? (pagination_page - 2) : 0;
    let page_limit_end = (pagination_page > 2) ? (pagination_page + 2) : 4;
    let limit_dif = total_active_page - pagination_page;
    if (total_active_page > 5 && limit_dif < 3) {
        page_limit_start = page_limit_start - ((limit_dif > 1) ? 1 : 2);
    }
    let total_page = parent.find('[data-pagination]').length;
    for (let i = 0; i < total_page; i++) {
        if (i < total_active_page && i >= page_limit_start && i <= page_limit_end) {
            parent.find('[data-pagination="' + i + '"]').slideDown(200);
        } else {
            parent.find('[data-pagination="' + i + '"]').slideUp(200);
        }
    }
    if (pagination_page > 0) {
        parent.find('.page_prev').removeAttr('disabled');
    } else {
        parent.find('.page_prev').prop('disabled', true);
    }
    if (pagination_page > 2 && total_active_page > 5) {
        parent.find('.ellipse_left').slideDown(200);
    } else {
        parent.find('.ellipse_left').slideUp(200);
    }
    if (pagination_page < total_active_page - 3 && total_active_page > 5) {
        parent.find('.ellipse_right').slideDown(200);
    } else {
        parent.find('.ellipse_right').slideUp(200);
    }
    if (pagination_page < total_active_page - 1) {
        parent.find('.page_next').removeAttr('disabled');
    } else {
        parent.find('.page_next').prop('disabled', true);
    }
    return true;
}
(function ($) {
    "use strict";
    $(document).on('click', '.wbtm_style .pagination_area .page_prev', function (e) {
        e.preventDefault();
        let parent = $(this).closest('.pagination_area');
        let page_no = parseInt(parent.find('.active_pagination').data('pagination')) - 1;
        parent.find('[data-pagination="' + page_no + '"]').trigger('click');
    });
    $(document).on('click', '.wbtm_style .pagination_area .page_next', function (e) {
        e.preventDefault();
        let parent = $(this).closest('.pagination_area');
        let page_no = parseInt(parent.find('.active_pagination').data('pagination')) + 1;
        parent.find('[data-pagination="' + page_no + '"]').trigger('click');
    });
    // Handle page number clicks
    $(document).on('click', '.wbtm_style .pagination_area [data-pagination]', function (e) {
        e.preventDefault();
        if (!$(this).hasClass('active_pagination')) {
            let parent = $(this).closest('.pagination_area');
            let main_parent = parent.closest('.wbtm_pagination_main_area');
            let page_no = parseInt($(this).data('pagination'));
            let per_page_item = parseInt(parent.find('input[name="pagination_per_page"]').val());
            let total_item = parseInt(parent.find('input[name="mp_total_item"]').val());
            let pagination_style = parent.find('input[name="pagination_style"]').val();
            
            // Only handle if this is not Load More style
            if (pagination_style !== 'load_more') {
                // Hide all items first
                main_parent.find('.wbtm_pagination_item').hide();
                
                // Show items for current page
                let start_item = page_no * per_page_item;
                let end_item = start_item + per_page_item;
                let count = 0;
                
                main_parent.find('.wbtm_pagination_item').each(function() {
                    if (count >= start_item && count < end_item) {
                        $(this).fadeIn(250);
                    }
                    count++;
                });
                
                // Update active states
                parent.find('.active_pagination').removeClass('active_pagination');
                $(this).addClass('active_pagination');
                
                // Update pagination UI
                wbtm_pagination_page_management(parent, page_no, total_item);
                
                // Scroll to first item if needed
                load_more_scroll(main_parent, page_no);
                
                // Load background images
                if (typeof wbtm_loadBgImage === 'function') {
                    wbtm_loadBgImage();
                }
            }
        }
    });
    //*************** Pagination Load More ***************//
    $(document).on('click', '.wbtm_style .pagination_load_more', function () {
        let pagination_page = parseInt($(this).attr('data-load-more')) + 1;
        let main_parent = $(this).closest('div.wbtm_pagination_main_area');
        let pagination_area = $(this).closest('.pagination_area');
        let per_page_item = parseInt(pagination_area.find('input[name="pagination_per_page"]').val());
        let count = 0;
        let end_item = (pagination_page + 1) * per_page_item;
        
        $(this).attr('data-load-more', pagination_page);
        
        main_parent.find('.wbtm_pagination_item').each(function () {
            if (count < end_item) {
                $(this).slideDown(250);
            }
            count++;
        });
        
        // Check if all items are visible and disable button if so
        setTimeout(function() {
            lode_more_init(main_parent);
            if (typeof wbtm_loadBgImage === 'function') {
                wbtm_loadBgImage();
            }
        }, 300);
    });
    function lode_more_init(main_parent) {
        if (main_parent.find('.wbtm_pagination_item:hidden').length === 0) {
            main_parent.find('[data-load-more]').attr('disabled', 'disabled');
        } else {
            main_parent.find('[data-load-more]').removeAttr('disabled');
        }
    }
    function load_more_scroll(parent, pagination_page) {
        let per_page_item = parseInt(parent.find('input[name="pagination_per_page"]').val());
        let start_item = pagination_page > 0 ? pagination_page * per_page_item : 0;
        let target = parent.find('.wbtm_pagination_item:nth-child(' + (start_item + 1) + ')');
        wbtm_pageScrollTo(target);
    }
}(jQuery));
//==============================================================Modal / Popup==========//
(function ($) {
    "use strict";
    $(document).on('click', '.wbtm_style [data-target-popup]', function () {
        let target = $(this).attr('data-active-popup', '').data('target-popup');
        $('body').addClass('noScroll').find('[data-popup="' + target + '"]').addClass('in').promise().done(function () {
            wbtm_loadBgImage();
            return true;
        });
    });
    $(document).on('click', 'div.wbtm_popup  .popupClose', function () {
        $(this).closest('[data-popup]').removeClass('in');
        $('body').removeClass('noScroll').find('[data-active-popup]').removeAttr('data-active-popup');
        return true;
    });
}(jQuery));
//==============================================================Slider=================//
(function ($) {
    "use strict";
    //=================initial call============//
    $('.wbtm_style .superSlider').each(function () {
        sliderItemActive($(this), 1);
    });
    //==============Slider===================//
    $(document).on('click', '.wbtm_style .superSlider [data-slide-target]', function () {
        if (!$(this).hasClass('activeSlide')) {
            let activeItem = $(this).data('slide-target');
            let parent = $(this).closest('.superSlider');
            sliderItemActive(parent, activeItem);
            parent.find('[data-slide-target]').removeClass('activeSlide');
            $(this).addClass('activeSlide');
        }
    });
    $(document).on('click', '.wbtm_style .superSlider .iconIndicator', function () {
        let parent = $(this).closest('.superSlider');
        let activeItem = parseInt(parent.find('.sliderAllItem').first().find('.sliderItem.activeSlide').data('slide-index'));
        if ($(this).hasClass('nextItem')) {
            ++activeItem;
        } else {
            --activeItem;
        }
        sliderItemActive(parent, activeItem);
    });
    function sliderItemActive(parent, activeItem) {
        let itemLength = parent.find('.sliderAllItem').first().find('[data-slide-index]').length;
        let currentItem = getSliderItem(parent, activeItem);
        let activeCurrent = parseInt(parent.find('.sliderAllItem').first().find('.sliderItem.activeSlide').data('slide-index'));
        let i = 1;
        for (i; i <= itemLength; i++) {
            let target = parent.find('.sliderAllItem').first().find('[data-slide-index="' + i + '"]').first();
            if (i < currentItem && currentItem !== 1) {
                sliderClassControl(target, currentItem, activeCurrent, 'prevSlider', 'nextSlider');
            }
            if (i === currentItem) {
                parent.find('.sliderAllItem').first().find('[data-slide-index="' + currentItem + '"]').removeClass('prevSlider nextSlider').addClass('activeSlide');
            }
            if (i > currentItem && currentItem !== itemLength) {
                sliderClassControl(target, currentItem, activeCurrent, 'nextSlider', 'prevSlider');
            }
            if (i === itemLength && itemLength > 1) {
                if (currentItem === 1) {
                    target = parent.find('.sliderAllItem').first().find('[data-slide-index="' + itemLength + '"]');
                    sliderClassControl(target, currentItem, activeCurrent, 'prevSlider', 'nextSlider');
                }
                if (currentItem === itemLength) {
                    target = parent.find('.sliderAllItem').first().find('[data-slide-index="1"]');
                    sliderClassControl(target, currentItem, activeCurrent, 'nextSlider', 'prevSlider');
                }
            }
        }
    }
    function sliderClassControl(target, currentItem, activeCurrent, add_class, remove_class) {
        if (target.hasClass('activeSlide')) {
            if (currentItem > activeCurrent) {
                target.removeClass('activeSlide').addClass(add_class);
            } else {
                target.removeClass('activeSlide').removeClass(remove_class).addClass(add_class);
            }
        } else if (target.hasClass(remove_class)) {
            target.removeClass(remove_class).delay(600).addClass(add_class);
        } else {
            if (!target.hasClass(add_class)) {
                target.addClass(add_class);
            }
        }
    }
    function getSliderItem(parent, activeItem) {
        let itemLength = parent.find('.sliderAllItem').first().find('[data-slide-index]').length;
        activeItem = activeItem < 1 ? itemLength : activeItem;
        activeItem = activeItem > itemLength ? 1 : activeItem;
        return activeItem;
    }
    //popup
    $(document).on('click', '.wbtm_style .superSlider [data-target-popup]', function () {
        let target = $(this).data('target-popup');
        let activeItem = $(this).data('slide-index');
        $('body').addClass('noScroll').find('[data-popup="' + target + '"]').addClass('in').promise().done(function () {
            sliderItemActive($(this), activeItem);
            wbtm_loadBgImage();
        });
    });
    $(document).on('click', '.wbtm_style .superSlider .popupClose', function () {
        $(this).closest('[data-popup]').removeClass('in');
        $('body').removeClass('noScroll');
    });
}(jQuery));
//======================================================================Outer Close==========//
(function ($) {
    "use strict";
    $(document).click(function (e) {
        let target = $(e.target);
        let popup = target.closest('[data-popup]');
        if (popup.length > 0) {
            let hLength = target.closest('.popupHeader').length;
            let bLength = target.closest('.popupBody').length;
            let fLength = target.closest('.popupFooter').length;
            if (hLength === 0 && bLength === 0 && fLength === 0) {
                popup.find('.popupClose').trigger('click');
            }
        }
        let wbtm_input_select_list = target.closest('.wbtm_input_select');
        if (wbtm_input_select_list.length === 0) {
            $('body').find('.wbtm_input_select_list').slideUp(250);
        }
    });
}(jQuery));

// --- Pagination Fix: Always re-initialize pagination after rendering ---
function wbtm_init_pagination_fix() {
    jQuery('.wbtm_pagination_main_area').each(function() {
        var main_parent = jQuery(this);
        var parent = main_parent.find('.pagination_area');
        
        if (parent.length > 0) {
            var page = parseInt(parent.find('.active_pagination').data('pagination')) || 0;
            var total = parseInt(parent.find('input[name="mp_total_item"]').val()) || 0;
            var per_page = parseInt(parent.find('input[name="pagination_per_page"]').val()) || 9;
            var pagination_style = parent.find('input[name="pagination_style"]').val() || 'load_more';
            
            // Initialize pagination display based on style
            if (total > per_page) {
                var count = 0;
                main_parent.find('.wbtm_pagination_item').each(function() {
                    if (pagination_style === 'load_more') {
                        // For Load More: Hide items beyond first page initially
                        if (count >= per_page) {
                            jQuery(this).hide();
                        }
                    } else {
                        // For page numbers: Hide items beyond first page initially
                        if (count >= per_page) {
                            jQuery(this).hide();
                        }
                    }
                    count++;
                });
                
                // Initialize Load More button if style is load_more
                if (pagination_style === 'load_more') {
                    lode_more_init(main_parent);
                }
            }
            
            // Only run page management for numbered pagination
            if (pagination_style !== 'load_more') {
                wbtm_pagination_page_management(parent, page, total);
            }
        }
    });
}

// Run on page load
jQuery(document).ready(function() {
    wbtm_init_pagination_fix();
    
    // Add delay to ensure all elements are loaded
    setTimeout(function() {
        wbtm_force_pagination_style_fix();
    }, 500);
});

// Also run on window load as backup
jQuery(window).on('load', function() {
    setTimeout(function() {
        wbtm_force_pagination_style_fix();
    }, 1000);
});

// Force fix pagination style display
function wbtm_force_pagination_style_fix() {
    jQuery('.wbtm_pagination_main_area').each(function() {
        var main_parent = jQuery(this);
        var pagination_areas = main_parent.find('.pagination_area');
        
        pagination_areas.each(function(index) {
            var pagination_area = jQuery(this);
            var style = pagination_area.find('input[name="pagination_style"]').val() || 'load_more';
            
            if (style === 'load_more') {
                // Hide page numbers, show load more
                pagination_area.find('.buttonGroup').hide();
                pagination_area.find('.pagination_load_more').show();
                
                // Re-bind Load More event
                pagination_area.find('.pagination_load_more').off('click').on('click', function(e) {
                    e.preventDefault();
                    wbtm_handle_load_more(jQuery(this));
                });
            } else {
                // Hide load more, show page numbers  
                pagination_area.find('.pagination_load_more').hide();
                pagination_area.find('.buttonGroup').show();
            }
            
            // Add style class for CSS targeting
            pagination_area.addClass('wbtm-style-' + style);
        });
        
        // If there are multiple pagination areas, hide all but the first
        if (pagination_areas.length > 1) {
            pagination_areas.not(':first').hide();
        }
    });
}

// Handle Load More functionality
function wbtm_handle_load_more(button) {
    let pagination_page = parseInt(button.attr('data-load-more')) + 1;
    let main_parent = button.closest('.wbtm_pagination_main_area');
    let pagination_area = button.closest('.pagination_area');
    let per_page_item = parseInt(pagination_area.find('input[name="pagination_per_page"]').val()) || 3;
    let total_items = parseInt(pagination_area.find('input[name="mp_total_item"]').val()) || 0;
    
    button.attr('data-load-more', pagination_page);
    
    // Calculate which items to show
    let start_item = 0;
    let end_item = (pagination_page + 1) * per_page_item;
    let count = 0;
    
    main_parent.find('.wbtm_pagination_item').each(function() {
        if (count < end_item) {
            jQuery(this).slideDown(250);
        }
        count++;
    });
    
    // Check if we should disable the button
    setTimeout(function() {
        let hidden_items = main_parent.find('.wbtm_pagination_item:hidden');
        if (hidden_items.length === 0) {
            button.attr('disabled', 'disabled');
        }
    }, 300);
}

// Run after AJAX loads passenger list (you may need to adjust selector/event for your use case)
jQuery(document).ajaxComplete(function(event, xhr, settings) {
    // Only re-init if passenger list or pagination is updated
    if (xhr.responseText && xhr.responseText.indexOf('pagination_area') !== -1) {
        wbtm_init_pagination_fix();
    }
});
// --- End Pagination Fix ---
