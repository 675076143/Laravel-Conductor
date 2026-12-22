const assert = require('node:assert/strict');
const { pathToFileURL } = require('node:url');
const { chromium } = require('playwright-core');

(async () => {
    const browser = await chromium.launch({ executablePath: process.env.CHROME_BIN });
    try {
        const page = await browser.newPage();
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        for (const scenario of ['rollout', 'recovery', 'floor']) {
            await page.goto(pathToFileURL(process.argv[2] + '/' + scenario + '.html').href);
            const card = await page.locator('.pool').innerText();
            assert.equal(await page.locator('.capacity-btn').count(), 1);
            if (scenario === 'rollout') {
                assert.match(card, /发布中/);
                assert.match(card, /可见 9 Pod · 生效目标 6 Pod/);
                assert.doesNotMatch(card, /缩容 -3/);
            } else if (scenario === 'recovery') {
                assert.match(card, /沿用/);
                assert.match(card, /约 13 分钟/);
            } else {
                assert.match(card, /当前 6 → 建议 8 Pod/);
                assert.equal(card.match(/自动建议/g)?.length, 1);
                assert.match(card, /自动建议 6 Pod/);
                await page.locator('.capacity-btn').click();
                assert.match(await page.locator('dialog[open]').innerText(), /自动 6 · 生效 8 Pod/);
                await page.keyboard.press('Escape');
            }
            assert.equal(await page.locator('.retired-queues[open]').count(), scenario === 'recovery' ? 1 : 0);
            assert.equal(await page.locator('.retired-queues tbody tr').count(), 1);
        }
        assert.deepEqual(errors, []);
        console.log('Scaling dashboard passed');
    } finally {
        await browser.close();
    }
})();
