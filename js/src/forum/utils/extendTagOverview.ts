import IndexSidebar from 'flarum/forum/components/IndexSidebar';
import type Mithril from 'mithril';
import app from 'flarum/forum/app';
import { extend, override } from 'flarum/common/extend';
import TagsPage from 'ext:flarum/tags/forum/components/TagsPage';
import type ItemList from 'flarum/common/utils/ItemList';
import type Tag from 'ext:flarum/tags/common/models/Tag';

function hiddenTagIds(): string[] {
  return app.forum.attribute<boolean>('blogHideTags') ? app.forum.attribute<string[]>('blogTags') : [];
}

function withoutHiddenTags(tags: Tag[]): Tag[] {
  const hidden = hiddenTagIds();

  return tags.filter((tag) => !hidden.includes(tag.id()!));
}

export default function extendTagOverview(): void {
  // TagsPage has no extension point for which tags it lists, so narrow the
  // arguments: the original methods, and others' changes to them, still run.
  override(TagsPage.prototype, 'tagTileListView', (original, pinned: Tag[]) => original(withoutHiddenTags(pinned)));
  override(TagsPage.prototype, 'cloudView', (original, cloud: Tag[]) => original(withoutHiddenTags(cloud)));

  extend(IndexSidebar.prototype, 'navItems', (items: ItemList<Mithril.Children>) => {
    hiddenTagIds().forEach((id) => items.remove(`tag${id}`));
  });
}
