"""Marketplace screenshots of the module pages, from the development HumHub
of tests/docker-compose.yml filled by tests/bin/dev-setup.sh.

Usage, from the module root (Chrome and selenium needed):
    python tests/bin/take-screenshots.py

English screenshots go to resources/screenshots (listed in module.json, shown
on the Marketplace); the same screenshots in Italian go to
resources/screenshots/it.
"""
import base64
import re
import subprocess
import time
from pathlib import Path

from selenium import webdriver
from selenium.webdriver.chrome.options import Options
from selenium.webdriver.common.by import By

BASE = 'http://localhost:8081'
REPO = Path(__file__).resolve().parents[2]
SETUP = (REPO / 'tests' / 'bin' / 'dev-setup.sh').read_text(encoding='utf-8')
USER = re.search(r"^ADMIN_USER=(\S+)", SETUP, re.M).group(1)
PW = re.search(r"^ADMIN_PASS='([^']+)'", SETUP, re.M).group(1)
COMPOSE = ['docker', 'compose', '-f', 'tests/docker-compose.yml', 'exec', '-T', 'db',
           'mariadb', '-u', 'humhub', '-phumhub', 'humhub', '-e']
CHROME = r'C:\Program Files\Google\Chrome\Application\chrome.exe'
TAB_SELECTOR = 'ul.nav-tabs.tab-menu a.nav-link[data-bs-toggle="tab"]'

TABS = ['settings', 'spaces', 'log', 'statistics']
LANGS = {
    'en': {'chrome': 'en-US', 'labels': ['Settings', 'Spaces', 'Log', 'Statistics']},
    'it': {'chrome': 'it-IT', 'labels': ['Impostazioni', 'Spazi', 'Registro', 'Statistiche']},
}
# The page of the module in a space of the demo data.
SPACE_URL = BASE + '/s/announcements/content-retention/space'


def set_user_language(code):
    subprocess.run(COMPOSE + ["UPDATE user SET language='%s' WHERE id=1" % code],
                   cwd=REPO, check=True, capture_output=True)


def tab_labels(driver):
    # Without the counter of the Spaces tab, "Spaces (3)".
    return [re.sub(r'\s*\(\d+\)$', '', el.text.strip())
            for el in driver.find_elements(By.CSS_SELECTOR, TAB_SELECTOR)]


def shoot(driver, out):
    driver.execute_cdp_cmd('Emulation.setDeviceMetricsOverride', {
        'width': 1280, 'height': 900, 'deviceScaleFactor': 1, 'mobile': False,
    })
    time.sleep(0.5)
    png = driver.execute_cdp_cmd('Page.captureScreenshot', {
        'format': 'png',
        'captureBeyondViewport': True,
    })
    with open(out, 'wb') as fh:
        fh.write(base64.b64decode(png['data']))
    print(out)


def run(lang, out_dir):
    cfg = LANGS[lang]
    out_dir.mkdir(parents=True, exist_ok=True)
    set_user_language(lang)
    o = Options()
    o.binary_location = CHROME
    o.add_argument('--headless=new')
    o.add_argument('--lang=' + cfg['chrome'])
    o.add_argument('--window-size=1280,1400')
    o.add_argument('--hide-scrollbars')
    o.add_experimental_option('prefs', {'intl.accept_languages': cfg['chrome']})
    d = webdriver.Chrome(options=o)
    try:
        d.get(BASE + '/user/auth/login')
        time.sleep(1.5)
        d.find_element(By.ID, 'login_username').send_keys(USER)
        d.find_element(By.ID, 'continue-button').click()
        time.sleep(1.5)
        d.find_element(By.ID, 'login_password').send_keys(PW)
        d.find_element(By.ID, 'login-button').click()
        time.sleep(2.5)

        d.get(BASE + '/content-retention/admin')
        time.sleep(3)
        labels = tab_labels(d)
        print(lang, 'tab labels:', labels)
        if labels != cfg['labels']:
            raise RuntimeError(f'Language check failed for {lang}: got {labels}, expected {cfg["labels"]}')

        links = d.find_elements(By.CSS_SELECTOR, TAB_SELECTOR)
        for i, name in enumerate(TABS):
            links[i].click()
            time.sleep(1.5)
            shoot(d, str(out_dir / f'{name}.png'))

        # The preview as an administrator opens it: with the button of the
        # settings tab.
        d.get(BASE + '/content-retention/admin')
        time.sleep(3)
        button = d.find_element(By.CSS_SELECTOR, 'a[href*="/content-retention/admin/preview"]')
        print(lang, 'preview button:', button.text)
        button.click()
        time.sleep(3)
        if '/admin/preview' not in d.current_url:
            raise RuntimeError(f'The preview button did not open the preview: {d.current_url}')
        shoot(d, str(out_dir / 'preview.png'))

        # The list of a space, as its administrators see it.
        d.get(SPACE_URL)
        time.sleep(3)
        if not d.find_elements(By.CSS_SELECTOR, 'a[href*="/content-retention/space/keep"], [data-action-url*="content-retention"], button[data-action-click], a[data-action-click]'):
            print(lang, 'warning: no keep button found on the page of the space')
        shoot(d, str(out_dir / 'space.png'))
    finally:
        d.quit()


if __name__ == '__main__':
    try:
        run('en', REPO / 'resources' / 'screenshots')
        run('it', REPO / 'resources' / 'screenshots' / 'it')
    finally:
        set_user_language('')
