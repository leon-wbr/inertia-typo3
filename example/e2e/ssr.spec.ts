import { expect, test } from "@playwright/test";

test("full page loads arrive rendered by the SSR server", async ({ request }) => {
  const html = await (await request.get("/")).text();

  // The SSR body replaces the mount point and keeps the page script.
  expect(html).toContain('<script data-page="app" type="application/json">');
  expect(html).toMatch(/<div[^>]*data-server-rendered="true"[^>]*>/);
  expect(html).toMatch(/<h1[^>]*>Home<\/h1>/);
  // The SSR head goes into the document head through TYPO3's PageRenderer.
  const head = html.slice(0, html.indexOf("</head>"));
  expect(head).toMatch(/<title[^>]*inertia[^>]*>Home – TYPO3 \+ Inertia<\/title>/);
});

test("the client hydrates the server-rendered page", async ({ page }) => {
  const errors: string[] = [];
  page.on("console", (message) => {
    if (message.type() === "error") errors.push(message.text());
  });
  page.on("pageerror", (error) => errors.push(error.message));

  await page.goto("/");
  await expect(page.locator("#app")).toHaveAttribute("data-server-rendered", "true");
  const nav = page.getByRole("navigation", { name: "Main" });
  await nav.getByRole("link", { name: "Features" }).click();
  await expect(page.getByRole("heading", { level: 1 })).toHaveText("Features");
  await expect(page).toHaveTitle("Features – TYPO3 + Inertia");

  expect(errors).toEqual([]);
});
