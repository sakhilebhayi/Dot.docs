import { expect, test, type Browser, type Page } from '@playwright/test';
import { users } from '../support/env';
import { as, expectNoSeriousA11y, waitSaved } from '../support/helpers';

/**
 * The editor's pages: separate sheets, with the text, header, footer and page number of each one inside its margins.
 * The documents are BrowserLayoutSeeder's, one per scenario.
 */

interface Layout {
    pages: number;
    outside: string[];
    heights: number[];
    gaps: number[];
    headerLeft: number;
    footerRight: number;
    bodyLeft: number;
    bodyRight: number;
    footers: string[];
}

/** Opens one of the seeded documents and waits for its pages. */
async function openLayout(browser: Browser, title: string): Promise<Page> {
    const page = await as(browser, users.owner);
    await page.goto('/documents?q=' + encodeURIComponent(title));
    await page.getByRole('link', { name: new RegExp(title) }).first().click();
    await expect(page.locator('.page-sheet').first()).toBeVisible();
    await page.evaluate(() => document.fonts.ready);
    await settled(page);

    return page;
}

/** Two frames with the same pages: every pass runs in a frame or shortly after the edit that asked for it. */
async function settled(page: Page): Promise<void> {
    await expect.poll(async () => {
        const sizes = () => page.evaluate(() => Array.from(document.querySelectorAll<HTMLElement>('.page-spacer'), (el) => el.style.height).join());
        const before = await sizes();
        await page.waitForTimeout(350);

        return before === await sizes();
    }).toBe(true);
}

/** Everything about the pages, in page px whatever the zoom. */
function readLayout(page: Page): Promise<Layout> {
    return page.evaluate(() => {
        const stage = document.querySelector<HTMLElement>('.page-stage')!;
        const paper = stage.querySelector<HTMLElement>('.paper')!;
        const css = getComputedStyle(stage);
        const px = (name: string) => parseFloat(css.getPropertyValue(name));
        const origin = stage.getBoundingClientRect();
        const scale = origin.width / px('--page-width');
        const box = (r: DOMRect) => ({
            top: (r.top - origin.top) / scale, bottom: (r.bottom - origin.top) / scale,
            left: (r.left - origin.left) / scale, right: (r.right - origin.left) / scale,
        });
        const sheets = Array.from(stage.querySelectorAll('.page-sheet'));
        const boxes = sheets.map((s) => box(s.getBoundingClientRect()));
        const bodyLeft = px('--page-margin-left');
        const bodyRight = px('--page-width') - px('--page-margin-right');

        // Text may hang a few px out of its line box; a picture, a row and a callout may not.
        const outside: string[] = [];
        const check = (r: DOMRect, slack: number, what: string) => {
            const b = box(r);
            const fits = boxes.some((s) => b.top >= s.top + px('--page-margin-top') - slack && b.bottom <= s.bottom - px('--page-margin-bottom') + slack);
            if (r.height > 0 && (!fits || b.left < bodyLeft - 1 || b.right > bodyRight + 8)) {
                outside.push(`${what} at ${Math.round(b.top)}-${Math.round(b.bottom)}`);
            }
        };
        const walker = document.createTreeWalker(paper, NodeFilter.SHOW_TEXT);
        const range = document.createRange();
        for (let node = walker.nextNode(); node; node = walker.nextNode()) {
            if (node.textContent?.trim()) {
                range.selectNodeContents(node);
                Array.from(range.getClientRects()).forEach((r) => check(r, 4, node!.textContent!.slice(0, 20)));
            }
        }
        paper.querySelectorAll('img, tr:not(.page-spacer), .callout').forEach((el) => check(el.getBoundingClientRect(), 2, el.tagName));

        const band = (kind: string) => {
            range.selectNodeContents(sheets[sheets.length - 1].querySelector(`.page-${kind} .page-band-text`)!);

            return box(range.getBoundingClientRect());
        };

        return {
            pages: sheets.length,
            outside,
            heights: Array.from(new Set(boxes.map((b) => Math.round(b.bottom - b.top)))),
            gaps: Array.from(new Set(boxes.slice(1).map((b, i) => Math.round(b.top - boxes[i].bottom)))),
            headerLeft: band('header').left,
            footerRight: band('footer').right,
            bodyLeft,
            bodyRight,
            footers: sheets.map((s) => s.querySelector('.page-footer')!.textContent ?? ''),
        };
    });
}

function expectSoundPages(layout: Layout, height = 1123): void {
    expect(layout.outside, 'nothing stands in a margin or between two pages').toEqual([]);
    expect(layout.heights, 'every page is the same size').toEqual([height]);
    if (layout.pages > 1) {
        expect(layout.gaps, 'every gap is the same').toEqual([28]);
    }
}

/** Puts the caret `offset` positions from a page break, the first one unless `spacer` names another. */
async function caretAtBreak(page: Page, offset: number, spacer = '.page-spacer'): Promise<void> {
    await page.evaluate(([by, selector]) => {
        const paper = document.querySelector<HTMLElement & { editor: any }>('.ProseMirror')!;
        const at = paper.editor.view.posAtDOM(paper.querySelector(selector)!, 0);
        paper.editor.commands.focus(at + by);
    }, [offset, spacer] as const);
    // TipTap gives the page the focus on the next frame.
    await expect(page.locator('.ProseMirror')).toBeFocused();
}

/** The page the caret is on, from 1. */
function caretPage(page: Page): Promise<number> {
    return page.evaluate(() => {
        const { view } = document.querySelector<HTMLElement & { editor: any }>('.ProseMirror')!.editor;
        const caret = view.coordsAtPos(view.state.selection.head);

        return 1 + Array.from(document.querySelectorAll('.page-sheet')).findIndex((s) => {
            const r = s.getBoundingClientRect();

            return caret.top >= r.top && caret.bottom <= r.bottom;
        });
    });
}

const scenarios: Array<{ title: string; least: number; most: number; height?: number }> = [
    { title: 'Layout one page', least: 1, most: 1 },
    { title: 'Layout two pages', least: 2, most: 2 },
    { title: 'Layout long', least: 11, most: 15 },
    { title: 'Layout headings', least: 5, most: 7 },
    { title: 'Layout tables and images', least: 8, most: 10 },
    { title: 'Layout custom margins', least: 3, most: 5, height: 816 },
    { title: 'Layout manual breaks', least: 4, most: 4 },
    { title: 'Layout lists', least: 4, most: 6 },
];

for (const { title, least, most, height } of scenarios) {
    test(`${title}: separate sheets, everything inside the margins, pages numbered`, async ({ browser }) => {
        const page = await openLayout(browser, title);
        const layout = await readLayout(page);

        expectSoundPages(layout, height);
        expect(layout.pages).toBeGreaterThanOrEqual(least);
        expect(layout.pages).toBeLessThanOrEqual(most);
        expect(layout.headerLeft, 'the header starts at the left margin').toBeCloseTo(layout.bodyLeft, 0);
        expect(layout.footers).toEqual(Array.from({ length: layout.pages }, (_, i) => `Page ${i + 1} of ${layout.pages}`));
    });
}

test('a document with no header or footer has empty margins', async ({ browser }) => {
    const page = await openLayout(browser, 'Layout no bands');
    const layout = await readLayout(page);
    expectSoundPages(layout);
    expect(new Set(layout.footers)).toEqual(new Set(['']));
});

test('a table that runs over repeats its header row on the next page', async ({ browser }) => {
    const page = await openLayout(browser, 'Layout tables and images');
    await expect(page.locator('.page-header-row').first()).toContainText('Item');
    // The copy is drawn, not part of the document.
    const text = await page.evaluate(() => document.querySelector<HTMLElement & { editor: any }>('.ProseMirror')!.editor.getText());
    expect(text.match(/Owner/g)).toHaveLength(1);
});

test('typing at the foot of a page moves the text on to the next one, and undo brings it back', async ({ browser }) => {
    const page = await openLayout(browser, 'Layout two pages');
    const before = await readLayout(page);
    await caretAtBreak(page, -1);
    expect(await caretPage(page)).toBe(1);

    await page.keyboard.press('Enter');
    for (let i = 0; i < 6; i++) {
        await page.keyboard.type(`Added line ${i}`);
        await page.keyboard.press('Enter');
    }
    await settled(page);
    expect(await caretPage(page), 'the caret follows its text').toBe(2);
    expectSoundPages(await readLayout(page));

    await page.evaluate(() => document.querySelector<HTMLElement & { editor: any }>('.ProseMirror')!.editor.commands.setContent('<p>Short</p>'));
    await settled(page);
    const short = await readLayout(page);
    expect(short.footers, 'pages that are no longer needed go').toEqual(['Page 1 of 1']);

    await page.keyboard.press('ControlOrMeta+z');
    await settled(page);
    expect((await readLayout(page)).pages).toBeGreaterThanOrEqual(before.pages);
});

test('editing at the end of a long document, scrolled far down, leaves every page as it was', async ({ browser }) => {
    const page = await openLayout(browser, 'Layout long');
    await page.evaluate(() => document.querySelector<HTMLElement & { editor: any }>('.ProseMirror')!.editor.commands.focus('end'));
    await expect(page.locator('.ProseMirror')).toBeFocused();
    for (let i = 0; i < 40; i++) {
        await page.keyboard.press('Backspace');
    }
    await settled(page);
    expectSoundPages(await readLayout(page));
});

test('the arrow keys and Shift step over a page break inside a paragraph', async ({ browser }) => {
    const page = await openLayout(browser, 'Layout long');
    // Fonts differ from machine to machine, and with them which breaks fall inside a paragraph: take the first that does.
    await caretAtBreak(page, -20, '.page-spacer-line');
    const before = await caretPage(page);
    expect(before).toBeGreaterThan(0);

    await page.keyboard.press('ArrowDown');
    await expect.poll(() => caretPage(page)).toBe(before + 1);
    await page.keyboard.press('ArrowUp');
    await expect.poll(() => caretPage(page)).toBe(before);
    await page.keyboard.press('Shift+ArrowDown');
    await expect.poll(() => caretPage(page)).toBe(before + 1);
    const selected = await page.evaluate(() => {
        const { state } = document.querySelector<HTMLElement & { editor: any }>('.ProseMirror')!.editor;

        return state.selection.to - state.selection.from;
    });
    expect(selected, 'about one line').toBeLessThan(140);
});

test('Ctrl+Enter starts a page that outlives a reload, and Backspace takes it out', async ({ browser }) => {
    const page = await openLayout(browser, 'Layout one page');
    await page.evaluate(() => document.querySelector<HTMLElement & { editor: any }>('.ProseMirror')!.editor.commands.focus('end'));
    await expect(page.locator('.ProseMirror')).toBeFocused();
    await page.keyboard.press('ControlOrMeta+Enter');
    await page.keyboard.type('After the break.');
    await waitSaved(page);
    expect(await caretPage(page)).toBe(2);

    await page.waitForTimeout(1500);
    await page.reload();
    await expect(page.locator('.page-sheet')).toHaveCount(2);
    expectSoundPages(await readLayout(page));

    // One Backspace at the top of the new page takes the break out again.
    await page.evaluate(() => {
        const { editor } = document.querySelector<HTMLElement & { editor: any }>('.ProseMirror')!;
        editor.commands.focus(editor.state.doc.content.size - 'After the break.'.length - 1);
    });
    await page.waitForTimeout(100);
    await page.keyboard.press('Backspace');
    await expect(page.locator('.page-sheet')).toHaveCount(1);
    await expect(page.locator('.ProseMirror')).toContainText('After the break.');
});

test('Ctrl+Enter in the middle of a paragraph sends the rest of it to a new page', async ({ browser }) => {
    const page = await openLayout(browser, 'Layout lists');
    const breaks = () => page.evaluate(() => {
        let count = 0;
        const { editor } = document.querySelector<HTMLElement & { editor: any }>('.ProseMirror')!;
        editor.state.doc.descendants((node: any) => void (count += node.type.name === 'pageBreak' ? 1 : 0));

        return count;
    });
    // Right after "The quarterly" in the first paragraph.
    await page.evaluate(() => {
        const { editor } = document.querySelector<HTMLElement & { editor: any }>('.ProseMirror')!;
        editor.commands.focus(editor.state.doc.firstChild.nodeSize + 1 + 'The quarterly'.length);
    });
    await expect(page.locator('.ProseMirror')).toBeFocused();
    await page.keyboard.press('ControlOrMeta+Enter');
    await page.keyboard.type('NEXT');
    await settled(page);

    expect(await breaks()).toBe(1);
    expect(await caretPage(page)).toBe(2);
    await expect(page.locator('.ProseMirror > p').first()).toHaveText('The quarterly');
    await expect(page.locator('.ProseMirror > p').nth(1)).toHaveText(/^NEXT ?figures/);
    expectSoundPages(await readLayout(page));
});

test('somebody who may only read the document sees the same pages', async ({ browser }) => {
    const owner = await openLayout(browser, 'Layout tables and images');
    const { pages } = await readLayout(owner);

    const page = await as(browser, users.outsider);
    await page.goto(owner.url());
    await expect(page.locator('.ProseMirror')).toHaveAttribute('contenteditable', 'false');
    await page.evaluate(() => document.fonts.ready);
    await expect(page.locator('.page-sheet')).toHaveCount(pages);
    await settled(page);
    expectSoundPages(await readLayout(page));
});

test('zooming changes the size of the pages and never where they break', async ({ browser }) => {
    const page = await openLayout(browser, 'Layout headings');
    const before = await readLayout(page);
    for (const zoom of ['0.5', '2']) {
        await page.locator('#doc-zoom').selectOption(zoom);
        const layout = await readLayout(page);
        expectSoundPages(layout);
        expect(layout.pages).toBe(before.pages);
        expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(1);
    }
    await page.locator('#doc-zoom').selectOption('auto');
});

test('the header and footer go where the page setup puts them', async ({ browser }) => {
    const page = await openLayout(browser, 'Layout no bands');
    await page.goto(page.url().replace(/\/edit$/, '/settings'));
    await page.locator('#set-header').fill('Board paper');
    await page.locator('#set-footer').fill('{{ page }} / {{ pages }}');
    await page.locator('#set-footerAlign').selectOption('right');
    await page.getByRole('button', { name: 'Save the page setup' }).click();
    await expect(page.getByText('Page setup saved.')).toBeVisible();
    await expectNoSeriousA11y(page, 'page setup');

    await page.goto(page.url().replace(/\/settings$/, '/edit'));
    await expect(page.locator('.page-footer').first()).toHaveText('1 / 2');
    const layout = await readLayout(page);
    expect(layout.headerLeft).toBeCloseTo(layout.bodyLeft, 0);
    expect(layout.footerRight, 'the page number ends at the right margin').toBeCloseTo(layout.bodyRight, 0);
});

test('Overview, the pages rail and Focus show the same pages, or none', async ({ browser }) => {
    const page = await openLayout(browser, 'Layout custom margins');
    const { pages } = await readLayout(page);
    const view = page.locator('#doc-view-mode');

    await view.selectOption('multi-page');
    await expect(page.locator('.dotdoc-multi-page-grid .dotdoc-thumbnail')).toHaveCount(pages);
    await expectNoSeriousA11y(page, 'the overview');
    await view.selectOption('focus');
    await expect(page.locator('.page-sheet').first()).toBeHidden();
    await expect(page.locator('.shell-header')).toBeHidden();
    // A reload starts in the page view, and the menu says so.
    await page.reload();
    await expect(page.locator('.page-sheet').first()).toBeVisible();
    await expect(view).toHaveValue('continuous');
    await settled(page);
    await view.selectOption('focus');
    await expect(page.locator('.page-sheet').first()).toBeHidden();
    await view.selectOption('continuous');
    expectSoundPages(await readLayout(page), 816);

    await page.getByRole('button', { name: 'Pages', exact: true }).click();
    await expect(page.locator('.dotdoc-thumbnail-rail .dotdoc-thumbnail')).toHaveCount(pages);
});

test('the PDF has the same sheets as the editor', async ({ browser }) => {
    const page = await openLayout(browser, 'Layout manual breaks');
    const { pages } = await readLayout(page);
    const pdf = await page.request.get(page.url().replace(/\/edit$/, '/preview.pdf'));
    expect(pdf.headers()['content-type']).toContain('application/pdf');
    const text = (await pdf.body()).toString('latin1');
    expect(text.match(/\/Type \/Page\b(?!s)/g)).toHaveLength(pages);
    expect(text).toMatch(/\/MediaBox \[0(?:\.0+)? 0(?:\.0+)? 595\.2\d+ 841\.8\d+\]/);
});
