import { site } from '../data/site';

export type Crumb = { name: string; path: string };

/** Приводит путь к виду canonical: с завершающим слешем (кроме корня). */
function normalizePath(path: string) {
  if (path === '/') return '/';
  return path.endsWith('/') ? path : `${path}/`;
}

/** JSON-LD BreadcrumbList для страниц с видимыми хлебными крошками. */
export function breadcrumbSchema(items: Crumb[]) {
  return {
    '@context': 'https://schema.org',
    '@type': 'BreadcrumbList',
    itemListElement: items.map((item, index) => ({
      '@type': 'ListItem',
      position: index + 1,
      name: item.name,
      item: new URL(normalizePath(item.path), site.url).toString(),
    })),
  };
}
