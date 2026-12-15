"""Browser acceptance for a disposable WordPress site with mocked provider HTTP."""

import csv
import gzip
import io
import json
import re

from playwright.sync_api import expect


def exercise(browser, base, fixture, wp, report, out, password, page_cache=False):
    def context(**kwargs):
        ctx = browser.new_context(ignore_https_errors=True, **kwargs)
        ctx.route('**/*', lambda route: route.continue_() if route.request.url.startswith((base+'/', 'blob:', 'data:')) else route.abort())
        return ctx

    ac = context(viewport={'width': 1440, 'height': 850})
    page = ac.new_page()
    page.goto(base+'/wp-login.php', wait_until='domcontentloaded')
    page.locator('#user_login').fill('lab-admin')
    page.locator('#user_pass').fill(password)
    with page.expect_navigation(wait_until='domcontentloaded'):
        page.locator('#wp-submit').press('Enter')
    editor = base + '/wp-admin/admin.php?page=tickloom-signups&tab=forms&edit=' + str(fixture['forms'][0])
    form_list = base + '/wp-admin/admin.php?page=tickloom-signups'
    page.goto(form_list, wait_until='domcontentloaded')
    expect(page.locator('[data-tickloom-review-card]')).to_have_count(0)
    page.goto(editor, wait_until='domcontentloaded')
    expect(page.get_by_text('Live preview', exact=True)).to_be_visible()
    button_label = page.locator('[name="config[button_label]"]')
    original_label = button_label.input_value()
    button_label.fill('Preview new label')
    preview_button = page.frame_locator('[data-preview-stage] > iframe:not(.tickloom-preview-pending)').locator('.tickloom-signup__submit')
    expect(preview_button).to_have_text('Preview new label', timeout=15000)
    button_label.fill(original_label)
    expect(preview_button).to_have_text(original_label, timeout=15000)
    expect(page.locator('[data-shortcode]')).to_have_value('[tickloom_signup id="'+str(fixture['forms'][0])+'"]')
    tabs = page.get_by_role('tablist', name='Editor sections')
    expect(tabs.get_by_role('tab')).to_have_count(6)
    expect(tabs.get_by_role('tab', name='Form fields')).to_have_attribute('aria-selected', 'true')
    tabs.get_by_role('tab', name='Form fields').focus()
    page.keyboard.press('ArrowRight')
    expect(tabs.get_by_role('tab', name='Appearance')).to_be_focused()
    expect(page.get_by_role('tabpanel', name='Appearance')).to_be_visible()
    page.get_by_role('button', name='Show all sections').click()
    for title in ('Form fields', 'Consents', 'Delivery', 'After submission', 'Appearance', 'Spam protection'):
        expect(page.get_by_role('heading', name=title, exact=True)).to_be_visible()
    page.get_by_role('button', name='Show all sections').click()
    side = page.get_by_role('complementary', name='Signups sidebar')
    expect(side.locator('.tickloom-companion img')).to_have_count(3)
    preview_link = side.get_by_role('link', name='Install Tickloom Countdown Timers', exact=True)
    expect(preview_link).to_have_attribute('href', re.compile(r'update\.php\?action=install-plugin&plugin=tickloom-countdown-timers&_wpnonce='))
    from_active = wp('eval', "echo is_plugin_active('tickloom-popups/tickloom-popups.php') ? 'on' : 'off';") == 'on'
    popup = 'Open Tickloom Popups' if from_active else 'Install Tickloom Popups'
    expect(side.get_by_role('link', name=popup, exact=True)).to_be_visible()
    page.locator('.tickloom-signups-layout').screenshot(path=str(out/'signups-editor.png'))
    page.set_viewport_size({'width': 390, 'height': 850})
    layout_columns = page.locator('.tickloom-signups-layout').evaluate("(node) => getComputedStyle(node).gridTemplateColumns.split(' ').length")
    assert layout_columns == 1
    expect(side.get_by_role('heading', name='Other Tickloom plugins')).to_be_visible()
    page.set_viewport_size({'width': 1440, 'height': 850})
    page.goto(form_list + '&tab=connections', wait_until='domcontentloaded')
    expect(side.locator('.tickloom-companion img')).to_have_count(3)
    report('ADMIN', 'Six keyboard-accessible editor tabs, live preview, mobile layout and local companion banners rendered. Banner links used the native install flow or opened an active plugin.', 'signups-editor.png')

    visitor = context()
    front = visitor.new_page()
    front.add_init_script("window.signupEvents=[]; document.addEventListener('tickloom:signup', e=>window.signupEvents.push(e.detail));")
    visitor.request.get(fixture['pages']['block'])
    captured = visitor.request.get(fixture['pages']['block']).text()
    assert '<form class="tickloom-signup ' in captured and 'name="token"' not in captured
    if page_cache:
        assert '<!-- super cache -->' in captured
        assert visitor.request.get(fixture['pages']['block']).text() == captured
    else:
        front.route(fixture['pages']['block'], lambda route: route.fulfill(status=200, content_type='text/html', body=captured))
    front.route('**/tickloom-signups/v1/token?*', lambda route: route.fulfill(
        status=503, json={'status': 'error', 'message': 'Temporary token error.'}), times=1)
    front.goto(fixture['pages']['block'], wait_until='domcontentloaded')
    form = front.locator('form.tickloom-signup')
    with front.expect_response(lambda res:'/tickloom-signups/v1/token' in res.url) as unavailable:
        form.get_by_label('Email', exact=True).fill('cached@example.test')
    assert unavailable.value.status == 503
    form.get_by_label('First name', exact=True).fill('Test name')
    form.get_by_text('I agree to receive the newsletter.', exact=True).click()
    expect(form.get_by_role('checkbox')).to_be_checked()
    submit = form.get_by_role('button', name='Subscribe', exact=True)
    submit.click()
    expect(form.get_by_role('status')).to_have_text('Temporary token error.')
    with front.expect_response(lambda res:'/tickloom-signups/v1/token' in res.url) as reply, \
            front.expect_response(lambda res:'/tickloom-signups/v1/submit' in res.url) as result:
        submit.click()
    assert reply.value.ok and 'no-store' in reply.value.headers['cache-control']
    assert result.value.ok and 'no-store' in result.value.headers['cache-control'], result.value.text()
    expect(form.get_by_role('status').get_by_text('STUDIO20',exact=True)).to_be_visible()
    assert front.evaluate('window.signupEvents[0].source.type') == 'block'
    stored = front.evaluate("localStorage.getItem('tickloom.subscriber')")
    assert stored is None
    assert 'page_url' not in result.value.request.post_data_json
    report('MINIMAL-DEFAULTS', 'A successful submission sent no page context and created no persistent subscriber marker.')
    if page_cache:
        assert visitor.request.get(fixture['pages']['block']).text() == captured
        report('WP-SUPER-CACHE', 'WP Super Cache served the same cached HTML before and after the submission while both REST endpoints returned no-store.')
    form.screenshot(path=str(out/'signups-form.png'))
    report('CACHED-BLOCK', 'The block recovered from a token error, accepted a click on the consent label, submitted via WordPress and showed the coupon.', 'signups-form.png')

    without_js = context(java_script_enabled=False)
    native = without_js.new_page()
    permalinks = wp('option','get','permalink_structure')
    try:
        wp('option','update','permalink_structure','')
        plain_page = base + '/?page_id=' + str(fixture['page_ids']['shortcode'])
        native.goto(plain_page, wait_until='domcontentloaded')
        native.get_by_label('Email',exact=True).fill('fallback@example.test')
        native.get_by_role('checkbox').check()
        native.get_by_role('button',name='Subscribe',exact=True).click()
        expect(native.locator('.tickloom-signup__status').get_by_text('STUDIO20',exact=True)).to_be_visible()
        assert native.url.startswith(plain_page + '&')
    finally:
        wp('rewrite','structure',permalinks)
    count = json.loads(wp('option','get','tickloom_signups_test_deliveries','--format=json'))
    assert count['requests']==2 and count['source']['type']=='shortcode'
    assert len(count['consents'])==1 and count['consents'][0]['version_id']>0
    report('NO-JS', 'With JavaScript disabled and plain permalinks enabled, WordPress returned to the original form and displayed the signed success notice.')

    wp('eval', "$opts = get_option('tickloom_signups_settings', array()); $opts['remember_subscriber'] = true; update_option('tickloom_signups_settings', $opts, false);")
    verification = context(java_script_enabled=False)
    verified = verification.new_page()
    verified.goto(fixture['pages']['verification'], wait_until='domcontentloaded')
    verified.get_by_label('Email', exact=True).fill('browser-doi@example.test')
    verified.get_by_role('checkbox').check()
    verified.get_by_role('button', name='Subscribe', exact=True).click()
    expect(verified.locator('.tickloom-signup__status')).to_contain_text('Check your inbox')
    expect(verified.get_by_text('AFTER-DOI', exact=True)).to_have_count(0)
    assert wp('option', 'get', 'tickloom_signups_test_verified_deliveries') == '0'
    receipt_url = verified.url
    verify_script_context = context()
    receipt = verify_script_context.new_page()
    receipt.goto(receipt_url, wait_until='domcontentloaded')
    assert receipt.evaluate("localStorage.getItem('tickloom.subscriber')") is None
    link = wp('option', 'get', 'tickloom_signups_test_confirmation_url')
    preview = verified.goto(link, wait_until='domcontentloaded')
    assert 'no-store' in preview.headers['cache-control']
    expect(verified.get_by_text('AFTER-DOI', exact=True)).to_have_count(0)
    assert wp('option', 'get', 'tickloom_signups_test_verified_deliveries') == '0'
    verified.get_by_role('button', name='Continue').click()
    expect(verified.get_by_text('AFTER-DOI', exact=True)).to_be_visible()
    receipt.goto(link, wait_until='domcontentloaded')
    assert receipt.evaluate("localStorage.getItem('tickloom.subscriber')") is None
    receipt.get_by_role('button', name='Continue').click()
    expect(receipt.get_by_text('AFTER-DOI', exact=True)).to_be_visible()
    receipt.wait_for_function("() => JSON.parse(localStorage.getItem('tickloom.subscriber'))?.forms.length === 1")
    assert set(receipt.evaluate("JSON.parse(localStorage.getItem('tickloom.subscriber'))")) == {'v', 'until', 'forms'}
    receipt.evaluate("localStorage.setItem('tickloom.subscriber', JSON.stringify({v:1, until:0, forms:[1]}))")
    receipt.goto(fixture['pages']['verification'], wait_until='load')
    assert receipt.evaluate("localStorage.getItem('tickloom.subscriber')") is None
    verify_script_context.close()
    assert wp('option', 'get', 'tickloom_signups_test_verified_deliveries') == '1'
    report('SITE-DOI', 'The no-JS form and email-link GET withheld the offer and made no provider writes. Confirmation made one delivery and displayed the coupon. Revisiting the confirmation with JavaScript set the subscriber marker without a second delivery.')

    page.goto(base+'/wp-admin/admin.php?page=tickloom-signups&tab=log',wait_until='domcontentloaded')
    expect(page.get_by_role('heading',name='Submission log')).to_be_visible()
    expect(page.get_by_role('cell',name='Subscribed',exact=True)).to_have_count(2)
    expect(page.locator('[data-tickloom-review-card]')).to_have_count(0)
    wp('eval', "$id=get_user_by('login','lab-admin')->ID; $state=get_user_option('tickloom_signups_review_prompt_v2',$id); if (empty($state['used_at'])) WP_CLI::error('The delivery-log visit was not observed.'); $state['used_at']-=8*DAY_IN_SECONDS; update_user_option($id,'tickloom_signups_review_prompt_v2',$state);")
    page.goto(editor, wait_until='domcontentloaded')
    expect(page.locator('[data-tickloom-review-card]')).to_have_count(0)
    no_js_admin = context(java_script_enabled=False, storage_state=ac.storage_state())
    review_page = no_js_admin.new_page()
    review_page.goto(form_list, wait_until='domcontentloaded')
    review = review_page.locator('[data-tickloom-review-card]')
    expect(review.get_by_role('button', name='Remind me later')).to_be_visible()
    review.screenshot(path=str(out/'signups-review.png'))
    review.get_by_role('button', name='Remind me later').click()
    expect(review_page.locator('#tickloom-review-links')).to_contain_text('Review preference saved.')
    review_page.goto(form_list, wait_until='domcontentloaded')
    expect(review).to_have_count(0)
    review_page.locator('#tickloom-review-links').get_by_role('button', name='Already reviewed').click()
    expect(review).to_have_count(0)
    assert wp('eval', "$id=get_user_by('login','lab-admin')->ID; echo get_user_option('tickloom_review_prompt_clock_v2',$id)['confirmed'] ? 'yes' : 'no';") == 'yes'
    no_js_admin.close()
    report('REVIEW-CARD', 'Only the primary form list rendered the review card after the seven-day wait. Snooze and footer confirmation worked with JavaScript disabled.', 'signups-review.png')
    page.goto(form_list + '&tab=log', wait_until='domcontentloaded')
    with page.expect_download() as downloaded:
        page.get_by_role('button',name='Export CSV',exact=True).click()
    exported = downloaded.value.path().read_text()
    rows=list(csv.DictReader(io.StringIO(exported)))
    assert 'cached@example.test' not in exported and not any('email' in row for row in rows)
    page.locator('table').screenshot(path=str(out/'signups-log.png'))
    report('CSV', 'A logged-in administrator exported the filtered log without an email column while local storage was disabled.', 'signups-log.png')

    plain = visitor.request.get(fixture['pages']['plain']).text()
    assert '/tickloom-signups/assets/signup.js' not in plain
    js = visitor.request.get(base+'/wp-content/plugins/tickloom-signups/assets/signup.js').body()
    assert len(gzip.compress(js)) < 10000
    report('FRONTEND-ASSETS', f'The form script is {len(gzip.compress(js))} gzip bytes and is absent on a page without a form.')
    for ctx in (ac,visitor,without_js,verification):
        ctx.close()
