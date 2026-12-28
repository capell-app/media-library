import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { after, before, test } from 'node:test'
import { chromium } from 'playwright'

const read = (path) =>
    readFileSync(new URL(`../../../../${path}`, import.meta.url), 'utf8')
// What an admin without a theme of its own loads: Filament's styles and ours, and none of the picker's Tailwind names.
const styles =
    read('vendor/filament/filament/dist/theme.css') +
    read('packages/media-library/resources/css/photo-picker.css')
const view = read(
    'vendor/awcodes/filament-curator/resources/views/livewire/curator-panel.blade.php',
)
const classes = (name) =>
    view.match(new RegExp(`class="([^"]*\\b${name}\\b[^"]*)"`))?.[1] ??
    assert.fail(`The picker's view has no ${name} any more`)

let browser
before(async () => {
    browser = await chromium.launch({ channel: process.env.PLAYWRIGHT_CHANNEL })
})
after(async () => {
    await browser?.close()
})

for (const width of [1440, 1115, 360]) {
    test(`the photo picker shows its photos with room to choose at ${width}px`, async (t) => {
        // Bug caught: the list of photos was 32px wide beside an upload box as wide as the window.
        const page = await browser.newPage({ viewport: { width, height: 900 } })
        t.after(() => page.close())

        const photos = Array.from(
            { length: 14 },
            () =>
                '<li><button type="button"><img alt="" src="data:image/gif;base64,R0lGODlhAQABAAAAACwAAAAAAQABAAA="></button></li>',
        ).join('')
        await page.setContent(`<!doctype html><html><head><style>${styles}</style></head><body>
            <div class="fi-modal-window" style="position: fixed; inset: 0"><div class="${classes('curator-panel')}">
                <div class="${classes('curator-panel-toolbar')}"><div></div><div><input type="search"></div></div>
                <div>
                    <div class="${classes('curator-panel-gallery')}"><ul></ul><ul class="${classes('curator-picker-grid')}">${photos}</ul></div>
                    <div class="${classes('curator-panel-sidebar')}"><div style="height: 300px">Add files</div></div>
                </div>
            </div></div></body></html>`)

        const { list, sizes, inARow } = await page.evaluate(() => {
            const boxes = [...document.querySelectorAll('li img')].map((e) =>
                e.getBoundingClientRect(),
            )

            return {
                list: document
                    .querySelector('.curator-panel-gallery')
                    .getBoundingClientRect().width,
                sizes: boxes.map(({ width, height }) =>
                    Math.min(width, height),
                ),
                inARow: boxes.filter(({ top }) => top === boxes[0].top).length,
            }
        })

        assert.ok(list >= Math.min(width, 1024) * 0.7, `list: ${list}px`)
        assert.ok(Math.min(...sizes) >= 80, `smallest: ${Math.min(...sizes)}px`)
        assert.ok(inARow >= 2, `in a row: ${inARow}`)
    })
}
