"""Exercise the shared signup contract in the companion plugins' real frames."""

import json
from urllib.parse import urlsplit

from playwright.sync_api import expect


def exercise(browser, base, campaigns, wp, report, out):
    def visit():
        context = browser.new_context(ignore_https_errors=True, viewport={'width': 1280, 'height': 850})
        context.route('**/*', lambda route: route.continue_() if route.request.url.startswith((base+'/', 'blob:', 'data:')) else route.abort())
        page = context.new_page()
        page.add_init_script("window.signupEvents=[]; document.addEventListener('tickloom:signup', e=>window.signupEvents.push(e.detail));")
        return context, page

    def fill(frame, email):
        frame.get_by_label('Email', exact=True).fill(email)
        frame.get_by_role('checkbox').check()
        frame.get_by_role('button', name='Subscribe', exact=True).click()

    def result(page, kind, campaign):
        page.wait_for_function('window.signupEvents.length === 1')
        detail = page.evaluate('window.signupEvents[0]')
        assert detail['source'] == {'type': kind, 'id': campaign['id']} and detail['formId'] == campaign['form']
        data_layer = page.evaluate('window.dataLayer.find(e => e.event === "tickloom_signup")')
        assert data_layer['tickloom_source_type'] == kind and data_layer['tickloom_source_id'] == campaign['id']
        assert '@' not in json.dumps(data_layer)
        mock = json.loads(wp('option','get','tickloom_signups_test_deliveries','--format=json'))
        assert mock['source'] == detail['source'] and mock['consents'][0]['version_id'] > 0
        return detail

    popup = campaigns['popup']
    visitor, page = visit()
    page.goto(popup['page'], wait_until='domcontentloaded')
    dialog = page.locator('[data-tickloom-source="popup:' + str(popup['id']) + '"]')
    frame = dialog.frame_locator('iframe.tickloom-provider-frame')
    expect(dialog).to_be_visible(timeout=9000)
    expect(frame.get_by_label('Email',exact=True)).to_be_visible()
    dialog.screenshot(path=str(out/'signups-popup.png'))
    fill(frame, 'popup@example.test')
    assert result(page, 'popup', popup)['closeContainer'] is True
    expect(dialog).to_be_hidden()
    page.reload(wait_until='domcontentloaded')
    page.wait_for_timeout(1450)
    expect(page.locator('dialog[open]')).to_have_count(0)
    page.goto(popup['page'] + '#tickloom-popup-' + str(popup['id']), wait_until='domcontentloaded')
    expect(page.locator('dialog[open] iframe')).to_be_visible(timeout=8000)
    page.evaluate("localStorage.setItem('tickloom.subscriber', JSON.stringify({v:1, until:0, forms:[1]}))")
    page.goto(popup['page'], wait_until='domcontentloaded')
    page.reload(wait_until='domcontentloaded')
    expect(dialog).to_be_visible(timeout=9000)
    assert page.evaluate("localStorage.getItem('tickloom.subscriber')") is None
    report('POPUP-SIGNUP', 'A submitted popup form reports its source, closes, skips automatic display upon reloading and still opens from its manual link.', 'signups-popup.png')
    report('COMPANION-MARKER-EXPIRY', 'An expired subscriber marker was removed before Popups could use it to suppress automatic display.')
    visitor.close()

    bar = campaigns['bar']
    second, page = visit()
    page.goto(bar['page'],wait_until='domcontentloaded')
    region = page.locator('[data-tickloom-source="bar:' + str(bar['id']) + '"]')
    frame = region.frame_locator('iframe.tickloom-provider-frame')
    expect(frame.locator('form.tickloom-signup--inline')).to_be_visible(timeout=9000)
    region.screenshot(path=str(out/'signups-bar.png'))
    fill(frame,'bar@example.test')
    assert result(page, 'bar', bar)['closeContainer'] is False
    expect(frame.get_by_role('status')).to_have_text('Thanks for joining from the bar.')
    expect(frame.get_by_label('Email', exact=True)).to_be_hidden()
    with page.expect_response(lambda response: '/resolve' in urlsplit(response.url).path):
        page.reload(wait_until='domcontentloaded')
    expect(page.locator('.tickloom-pb-bar')).to_have_count(0)
    report('BAR-SIGNUP', 'A signup in the inline bar logs its source, leaves the confirmation visible after success and suppresses the bar on the next visit.', 'signups-bar.png')
    second.close()

    redirect = campaigns['redirect']
    third, page = visit()
    page.goto(redirect['page'] + '#tickloom-popup-' + str(redirect['id']), wait_until='domcontentloaded')
    frame = page.frame_locator('dialog[open] iframe.tickloom-provider-frame')
    fill(frame,'redirect@example.test')
    page.wait_for_url(redirect['destination'], wait_until='domcontentloaded')
    report('EMBEDDED-REDIRECT', 'An accepted signup in a popup frame redirected the containing page to the form’s configured same-site destination.')

    legacy = campaigns['legacy']
    page.goto(legacy['page'] + '#tickloom-popup-' + str(legacy['id']), wait_until='domcontentloaded')
    form = page.locator('dialog[open] form.tickloom-popup-subscription')
    expect(form).to_be_visible(timeout=9000)
    form.get_by_role('textbox').first.fill('local-lead@example.test')
    form.get_by_role('checkbox').check()
    with page.expect_response(lambda response: '/subscribe' in urlsplit(response.url).path) as delivered:
        form.get_by_role('button', name='Subscribe', exact=True).click()
    assert delivered.value.ok and delivered.value.json()['accepted'] is True
    expect(page.get_by_text('Thank you for subscribing.', exact=True)).to_be_visible()
    report('BUILT-IN-FORM', 'The existing Popups subscription form still accepts a signup and displays its confirmation after loading its controls on demand.')
    third.close()
