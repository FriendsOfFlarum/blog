import { beforeAll, beforeEach, expect, it } from '@jest/globals';
import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import mq from 'mithril-query';
import app from 'flarum/forum/app';
import Extend from 'flarum/common/extenders';
import IndexSidebar from 'flarum/forum/components/IndexSidebar';
import addTagList from 'ext:flarum/tags/forum/addTagList';
import tagsExtend from 'ext:flarum/tags/common/extend';
import type Tag from 'ext:flarum/tags/common/models/Tag';
import TagsPage from 'ext:flarum/tags/forum/components/TagsPage';
import extendTagOverview from '../../../src/forum/utils/extendTagOverview';

const tags: Record<string, { id: string; position: number | null }> = {
  General: { id: '1', position: 0 },
  News: { id: '2', position: 1 },
  Support: { id: '3', position: 2 },
  Articles: { id: '4', position: null },
  Hints: { id: '5', position: null },
};

// flarum/tags registers this in its forum extenders, which can't be imported without flarum/deck.
const tagRoute = new Extend.Routes()
  .add('tags', '/tags', TagsPage)
  .add('tag', '/t/:tags', TagsPage)
  .helper('tag', (tag: Tag) => app.route('tag', { tags: tag.slug() }));

beforeAll(() => {
  bootstrapForum();
  app.bootExtensions({ 'flarum-tags': { extend: [...tagsExtend, tagRoute] } });
  app.boot();
  Object.assign(app, { currentTag: () => undefined });
  addTagList();
  extendTagOverview();
});

beforeEach(() => {
  app.forum.pushAttributes({ blogHideTags: true, blogTags: ['2', '4'] });
});

function pushTags(names = Object.keys(tags)): Tag[] {
  return names.map(
    (name) =>
      app.store.pushObject<Tag>({ type: 'tags', id: tags[name].id, attributes: { name, slug: name.toLowerCase(), position: tags[name].position } })!
  );
}

/** Renders the page's lists for the given tags, without the page shell around them. */
function shownTags(names?: string[]): string[] {
  const page = new TagsPage();

  Object.assign(page, { loading: false, tags: pushTags(names) });

  const out = mq({ view: () => m('div', page.contentItems().toArray()) });

  return [...out.find('.TagTile-name'), ...out.find('.TagCloud .TagLabel')].map((element) => element.textContent!.trim());
}

it('hides primary and secondary blog tags from the tags page', () => {
  expect(shownTags()).toEqual(['General', 'Support', 'Hints']);
});

it('hides the right tags whatever order they are listed in', () => {
  expect(shownTags(['News', 'Support', 'General', 'Hints', 'Articles'])).toEqual(['Support', 'General', 'Hints']);
});

it('leaves every tag in place when the setting is off', () => {
  app.forum.pushAttributes({ blogHideTags: false });

  expect(shownTags()).toEqual(['General', 'News', 'Support', 'Articles', 'Hints']);
});

it('hides blog tags from the sidebar', () => {
  pushTags();

  const keys = Object.keys(new IndexSidebar().navItems().toObject()).filter((key) => /^tag\d/.test(key));

  expect(keys.sort()).toEqual(['tag1', 'tag3', 'tag5']);
});
