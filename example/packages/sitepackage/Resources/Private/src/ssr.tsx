// The SSR server (pnpm build:ssr, then node var/ssr/ssr.js): TYPO3 posts
// each full page load's page object here and sends the rendered HTML.
import { createInertiaApp, type ResolvedComponent } from "@inertiajs/react";
import createServer from "@inertiajs/react/server";
import { renderToString } from "react-dom/server";

const pages = import.meta.glob<{ default: ResolvedComponent }>("./Pages/**/*.tsx");

createServer(
  (page) =>
    createInertiaApp({
      page,
      render: renderToString,
      resolve: async (name) => {
        const component = pages[`./Pages/${name}.tsx`];
        if (!component) {
          throw new Error(`Unknown page component: ${name}`);
        }
        return (await component()).default;
      },
      setup: ({ App, props }) => <App {...props} />,
    }),
  { host: "127.0.0.1" },
);
