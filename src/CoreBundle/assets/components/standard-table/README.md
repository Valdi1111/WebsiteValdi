# Standard Table Component System & Developer Guide (Ant Design 6.x)

> 💡 **Companion Guide:** For backend API specifications, DQL mapping, Doctrine 3.x pagination, and server-side filter evaluation, see the **[Backend Standard Table Guide](../../../src/Model/StandardTable/README.md)**.

## 1. Overview & Architecture

The **Standard Table System** is a unified, modular table suite built on top of [Ant Design 6.x](https://ant.design/components/table). It decouples presentational rendering from data management, providing consistent UI behavior, advanced multi-condition filtering, column visibility toggles, text search highlighting, and responsive mobile adaptations.

### Component Hierarchy

```
┌────────────────────────────────────────────────────────┐
│               Data Orchestration Layer                 │
│         [RemoteTable]     or     [LocalTable]          │
└───────────────────────────┬────────────────────────────┘
                            │
                            ▼
┌────────────────────────────────────────────────────────┐
│                   BaseTable (Card Shell)               │
│  ┌──────────────────────────────────────────────────┐  │
│  │ TableToolbar (Title, Badges, Reload, Settings)   │  │
│  ├──────────────────────────────────────────────────┤  │
│  │ TableFilterRibbon (Active rule chips & edit)     │  │
│  ├──────────────────────────────────────────────────┤  │
│  │ Ant Design <Table> (Decorated via Hook)          │  │
│  ├──────────────────────────────────────────────────┤  │
│  │ TableMobileFilterDrawer (Responsive bottom sheet)│  │
│  └──────────────────────────────────────────────────┘  │
└────────────────────────────────────────────────────────┘
```

### Ant Design 6.x Modernization Highlights

* **React 18 & 19 Native**: Full compatibility with concurrent rendering, strict mode lifecycles, and no legacy `findDOMNode` dependencies.
* **Pure CSS Variables (`cssVar`) Engine**: Ant Design 6.x styles components using CSS variables by default. Dynamic tokens queried via `theme.useToken()` in `MultiFilterDropdown` and `useProcessedColumns` seamlessly react to dark/light theme shifts without costly CSS-in-JS re-evaluations.
* **Semantic Structure Configuration**: Deep DOM customization is managed cleanly via the `styles` and `classNames` props on `Card`, `Table`, `Modal`, and `Drawer`.
* **Deprecation-Free Dropdown Controls**: Filter dropdown open states are controlled via `filterDropdownProps: { open, onOpenChange }` rather than deprecated top-level flags.

### Core Responsibilities

| Component / Hook | Role & Responsibility |
| --- | --- |
| **`BaseTable`** | Pure presentational container. Renders the surrounding Ant Design `Card`, headers, filter summary ribbon, responsive mobile drawer, and underlying `Table`. It is completely agnostic of how data is queried. |
| **`RemoteTable`** | State orchestrator for server-side endpoints. Manages server pagination `(current, pageSize)`, serializes multi-condition filter structures for REST/DQL APIs, and handles sorting. |
| **`LocalTable`** | State orchestrator for in-memory datasets. Applies client-side filtering via `localTableUtils`, client-side sorting, and client-side pagination slicing without API calls. |
| **`useProcessedColumns`** | Column decoration engine. Injects controlled sorting/filtering state, binds custom dropdowns (`MultiFilterDropdown`), handles automatic date/tag formatting, text search highlighting, and tooltip wrappers. |
| **`MultiFilterDropdown`** | Advanced desktop filter popover. Allows chaining multiple conditions per column with customizable operators (`like`, `eq`, `between`, `dateRange`, etc.), input types, and keyboard navigation. |
| **`TableFilterRibbon`** | Summary ribbon rendered above the table rows. Displays active filter rules as interactive Ant Design tags with click-to-focus and close-to-remove actions. |
| **`TableToolbar`** | Top toolbar featuring table titles, subtitles, filtered/unfiltered record counters, custom action buttons, reload trigger, and column visibility checkboxes. |
| **`TableMobileFilterDrawer`** | Responsive bottom sheet drawer replacing popover dropdowns on screens narrower than `sm` (`< 576px`). |

---

## 2. Column Configuration Reference

The column definition object extends the standard Ant Design `TableColumnType` with declarative attributes for filtering, value formatting, tag styling, and tooltips.

### Core Properties

| Property | Type | Default | Description |
| --- | --- | --- | --- |
| `dataIndex` | `string` | *(Required)* | Record key path representing the field value. |
| `title` | `ReactNode` | *(Required)* | Header label. Automatically enhanced with an active rules count badge when filtered. |
| `key` | `string` | `col.dataIndex` | Unique React key identifier. |
| `hidden` | `boolean` | `false` | When `true`, column is hidden by default but can be toggled on via the Column Settings popover. |
| `sorter` | `boolean \| Function` | `false` | Enables sorting. In `RemoteTable`, set to `true` to delegate to backend. In `LocalTable`, set to `true` for standard comparison or pass a custom comparator `(a, b, order) => number`: its result is reversed in descending order, `order` (`"ascend"` or `"descend"`) lets it keep some rows on top in both directions. |
| `defaultSortOrder` | `'ascend' \| 'descend'` | `undefined` | Initial sort direction on mount. |
| `align` | `'left' \| 'center' \| 'right'` | `'left'` | Column text alignment. |
| `width` | `number \| string` | `undefined` | Explicit column width (e.g. `120`, `"15%"`). |
| `fixed` | `'left' \| 'right' \| boolean` | `false` | Fixes the column horizontally during table scrolling. |
| `ellipsis` | `boolean` | `false` | Truncates overflowing cell content with an ellipsis. |

### Value Formatting (`valueType`)

The `valueType` prop automatically injects preconfigured cell formatters if no custom `render` function is provided.

| `valueType` | Input Types | Formatting Behavior |
| --- | --- | --- |
| `'datetime'` | ISO 8601 string | Formatted using `formatDateTimeFromIso(val)`, in the Italian locale (e.g., `10 ott 2026, 21:46`). Renders `"-"` if empty. For a Unix timestamp use a custom `render` with `formatDateTimeFromTimestamp`. |
| `'date'` | ISO 8601 string | Formatted using `formatDateFromIso(val)`, in the Italian locale (e.g., `10 ott 2026`). Renders `"-"` if empty. For a Unix timestamp use a custom `render` with `formatDateFromTimestamp`. |
| `'tags'` | String, array of strings, JSON array | Renders values as Ant Design `<Tag>` components. Normalizes inputs, maps labels and colors against `tagCatalog` / `tagColorMap`, and renders inside an auto-wrapping `<Space>`. |
| `undefined` | Primitive scalar | Renders the raw value directly, with automatic search highlighting if text search is active. |

---

### Filtering System (`filterType` & `filterOperators`)

The system supports two distinct filtering paradigms based on `filterType`:

#### 1. Advanced Multi-Condition Filtering (`text`, `number`, `date`)

Renders `MultiFilterDropdown` on desktop and the mobile drawer on small screens. Supports adding multiple conditions per column.

```javascript
{
    title: "Episode Count",
    dataIndex: "num_episodes",
    filterType: "number",
    filterOperators: ["eq", "gt", "lt", "between"], // Optional whitelist
}
```

##### Supported Filter Types and Operators:

| `filterType` | Available Operators | Input UI |
| --- | --- | --- |
| `'text'` | `like`, `notLike`, `startsWith`, `endsWith`, `exact`, `neq`, `empty`, `notEmpty` | Ant Design `Input` |
| `'number'` | `eq`, `neq`, `gt`, `gte`, `lt`, `lte`, `between` | Ant Design `InputNumber` (dual inputs for `between`) |
| `'date'` | `dateRange`, `dateExact`, `fromDate`, `toDate` | Ant Design `DatePicker` / `RangePicker`; the rule holds `YYYY-MM-DD` strings (a pair for `dateRange`) |

> **Operator Whitelist (`filterOperators`)**: By passing an array of operator keys (e.g. `["eq", "gt", "lt"]`), you can restrict the options available in the operator dropdown.

> **Unit (`filterUnit`)**: On a `number` column of a `LocalTable`, `filterUnit: { label: "MB", size: 1024 * 1024 }` lets the user type megabytes while the rows hold bytes. `RemoteTable` does not send the unit.

#### 2. Enum & Tag Checkbox Filtering (`tags` or omitted)

When `filterType: "tags"` or `filters` are supplied without an advanced `filterType`, the column renders standard Ant Design checkbox list filtering.

```javascript
{
    title: "Status",
    dataIndex: "status",
    valueType: "tags",
    filterType: "tags",
    tagCatalog: STATUS_CATALOG,
}
```

When `tagCatalog` is provided alongside `filterType: "tags"`, the column's filter menu is **automatically populated** with labeled and color-coded tags without needing to manually define `col.filters`.

The menu on desktop and the drawer on phones show the same entries (`buildTagFilters(col)` in `useProcessedColumns.js`). In the drawer each choice is applied at once and the drawer stays open for the next one, until "Done".

---

### Tag Catalog & Color Customization

When using `valueType: "tags"` or `filterType: "tags"`, configure visual catalogs via `tagCatalog` (aliases: `tagColorMap`, `valueEnum`).

#### Catalog Object Structure:

```javascript
const STATUS_CATALOG = {
    watching: {
        text: "Watching",              // Human-readable label
        color: "processing",           // AntD preset or hex color (#1677ff, green, cyan)
        icon: <SyncOutlined spin />,   // Optional AntD icon component
        variant: "filled",             // Optional AntD 6 variant: 'outlined' | 'filled' | 'solid'
    },
    completed: {
        text: "Completed",
        color: "success",
        icon: <CheckCircleOutlined />,
    },
    dropped: {
        text: "Dropped",
        color: "error",
    },
};
```

#### Additional Tag Styling Properties:

| Property | Type | Description |
| --- | --- | --- |
| `tagColor` | `string` | Ant Design preset or hex color of the tags that have no color in the catalog (e.g. `tagColor: "cyan"`). |
| `tagRandomColor` | `boolean` | When `true`, a tag without a color in the catalog and without `tagColor` gets a deterministic color hashed from its string value. |
| `variant` / `tagVariant` | `'outlined' \| 'filled' \| 'solid'` | Global tag variant applied to tags in this column. |

---

### Tooltip Integration (`tooltipDataIndex` & `tooltip`)

Wrap any cell's output (whether generated by `valueType: "tags"`, a date formatter, or a custom `render` function) inside an Ant Design `<Tooltip>` without writing repetitive boilerplate:

| Property | Type | Description |
| --- | --- | --- |
| `tooltipDataIndex` | `string` | Extracts a field from the row `record`. If truthy, wraps the cell output in a `<Tooltip title={record[col.tooltipDataIndex]}>`. |
| `tooltip` | `(text, record) => ReactNode` | Dynamic callback function. Returns tooltip content or `null`/`undefined` to omit. |

#### Example: Error Tooltip on Status Tag

```javascript
{
    title: "State",
    dataIndex: "state",
    valueType: "tags",
    filterType: "tags",
    tagCatalog: STATUS_CATALOG,
    tooltipDataIndex: "last_error", // If record.last_error exists, hovers will show the error message
}
```

---

### Automatic Search Text Highlighting

When a user filters a column with `filterType: "text"` using partial matching operators (`like`, `startsWith`, `endsWith`, `exact`, `notLike`), `useProcessedColumns` automatically wraps cell matches in a `<Highlighter>` tag using Ant Design 6.x token background highlights (`token.controlItemBgActiveHover`).

* Works on default scalar text rendering.
* Works on **custom `render` functions** returning strings or numbers without extra configuration.

---

## 3. RemoteTable Specification & Example

`RemoteTable` handles remote pagination, server-side sorting, and multi-condition filter queries.

### Component Props

| Prop | Type | Default | Description |
| --- | --- | --- | --- |
| `fetchData` | `(params, options?) => Promise<AxiosResponse>` | *(Required)* | Async function receiving `{ pagination, filters, sorter }` and returning `{ data: { rows, count, total_count } }`. The silent reloads (`reloadSignal`) also pass `options = { silent: true }`, so that it can skip its own error toast; every other load passes the query only. |
| `reloadSignal` | `any` | `undefined` | Optional. Each time its value changes after the first render, the table reloads **silently** (see [Silent reloads](#silent-reloads-reloadsignal)). Leaving it out changes nothing. |
| `columns` | `Array<ColumnConfig>` | `[]` | Declarative column configuration array. |
| `title` | `ReactNode` | `undefined` | Header title string or component. |
| `subtitle` | `ReactNode` | `undefined` | Header description. Not shown on a phone, unless `compactHeaderOnMobile` is set. |
| `extraToolbarActions` | `ReactNode` | `null` | Elements appended to the header toolbar (buttons, selectors). |
| `rowKey` | `string \| Function` | `"id"` | Primary key identifier for rows. |
| `fillHeight` | `boolean` | `false` | When `true`, card and table expand to 100% height of parent container with scrollable body. |
| `compactHeaderOnMobile` | `boolean` | `false` | On a phone, keeps the title and the actions on one row, with the subtitle on one line under the title. Without it the actions go under the title when they do not fit beside it. |
| `size` | `'small' \| 'middle' \| 'large'` | `'middle'` | Ant Design table size. |
| `onRow` | `(record) => Object` | `undefined` | Ant Design `onRow` callback (e.g. click listeners). |

`RemoteTable` has no row selection: it only knows the rows of the current page.

* **Page past the end:** when the rows of the last page are gone (deleted, for example), the table goes back to the last page that exists. `LocalTable` does the same.
* **Failed load:** the previous rows stay, under an alert with "Try again", until a request succeeds.
* **Hidden columns:** a column hidden from the Column Settings keeps its filter and its order. A click on its filter in the ribbon shows it again.

### Silent reloads (`reloadSignal`)

A page that learns that its rows changed on the server (a live update, e.g. the Mercure events of the anime downloads) passes a value that changes each time, typically a counter: `reloadSignal={changesVersion}`.

* **What it keeps:** the same page, page size, filters and sorter. Unlike a `key` change, nothing is remounted or reset.
* **No spinner, no error:** the rows stay as they are until the new ones arrive; a failed reload keeps them and shows nothing. `fetchData` receives `{ silent: true }` as its second argument to skip its own error toast:

  ```jsx
  fetchData={(params, options) => options?.silent
      ? api.downloads().table(params)                      // no toast
      : api.withErrorHandling().downloads().table(params)}
  ```
* **First render:** its value is only remembered (the mount already loads the rows).
* **Sequencing:** every request, normal or silent, is numbered, and only the answer of the newest one is applied or may stop the spinner: an older answer arriving late never overwrites newer rows. At most one silent reload runs at a time plus one queued (the signals arriving meanwhile merge into it). A silent reload waits while a normal load (page, filters, sorter, the toolbar's reload) runs and starts once it is over; a normal load started during a silent reload makes the silent answer obsolete. A silent reload reads the current page, filters, sorter and `fetchData` when it starts.
* **Stuck requests:** a request still pending after 30 s no longer holds the silent reloads back (the API client has no timeout: a request that never settles would otherwise stop them for good). An answer that cannot be read is ignored like a failure.

### Complete `RemoteTable` Implementation

```jsx
import React, { useState } from "react";
import { Button, message } from "antd";
import { SyncOutlined, CheckCircleOutlined, CloseCircleOutlined, CloudSyncOutlined } from "@ant-design/icons";
import RemoteTable from "@CoreBundle/components/standard-table/RemoteTable";
import { useBackendApi } from "@AnimeBundle/components/BackendApiContext";
import { useTracker } from "@AnimeBundle/components/TrackerContext";
import TrackerSelector from "@AnimeBundle/components/TrackerSelector";

const STATUS_CATALOG = {
    watching: { text: "Watching", color: "processing", icon: <SyncOutlined spin /> },
    completed: { text: "Completed", color: "success", icon: <CheckCircleOutlined /> },
    dropped: { text: "Dropped", color: "error", icon: <CloseCircleOutlined /> },
};

const MEDIA_TYPES = {
    tv: { text: "TV" },
    movie: { text: "Movie" },
    ova: { text: "OVA" },
};

export default function AnimeRemoteLibrary() {
    const { tracker } = useTracker();
    const api = useBackendApi();
    const [selectedAnime, setSelectedAnime] = useState(null);

    const columns = [
        {
            title: "ID",
            dataIndex: "id",
            width: 90,
            fixed: "left",
            sorter: true,
            defaultSortOrder: "descend",
            filterType: "number",
            filterOperators: ["eq", "gt", "lt"],
        },
        {
            title: "Title",
            dataIndex: "title",
            sorter: true,
            filterType: "text",
            filterOperators: ["like", "startsWith", "exact"],
        },
        {
            title: "English Title",
            dataIndex: "title_en",
            filterType: "text",
            hidden: true, // Hidden by default, togglable from Column Settings
        },
        {
            title: "Episodes",
            dataIndex: "num_episodes",
            width: 110,
            sorter: true,
            filterType: "number",
        },
        {
            title: "Type",
            dataIndex: "media_type",
            width: 100,
            valueType: "tags",
            filterType: "tags",
            tagColor: "cyan",
            tagCatalog: MEDIA_TYPES,
        },
        {
            title: "Status",
            dataIndex: "status",
            width: 140,
            valueType: "tags",
            filterType: "tags",
            tagCatalog: STATUS_CATALOG,
            tooltipDataIndex: "status_notes", // Displays tooltip if status_notes exists
        },
        {
            title: "Score",
            dataIndex: "score",
            width: 110,
            sorter: true,
            filterType: "number",
        },
    ];

    const handleSync = async () => {
        await api.withErrorHandling().listAnime().refresh(tracker);
        message.success("Refreshing anime list cache..."); // the request only queues the refresh
    };

    return (
        <RemoteTable
            key={tracker} // Reset state and reload whenever tracker changes
            title="Anime Library"
            subtitle="Browse and monitor synced series with real-time server pagination"
            columns={columns}
            rowKey="id"
            fillHeight={true}
            fetchData={(params) => api.withErrorHandling().listAnime().table(tracker, params)}
            extraToolbarActions={
                <div style={{ display: "flex", gap: 8, alignItems: "center" }}>
                    <TrackerSelector />
                    <Button type="primary" icon={<CloudSyncOutlined />} onClick={handleSync}>
                        Sync Library
                    </Button>
                </div>
            }
            onRow={(record) => ({
                onClick: () => setSelectedAnime(record),
                style: { cursor: "pointer" },
            })}
        />
    );
}
```

---

## 4. LocalTable Specification & Example

`LocalTable` operates on client-side datasets loaded into memory. It handles filtering, multi-condition rule evaluations, sorting, and pagination locally.

### Component Props

| Prop | Type | Default | Description |
| --- | --- | --- | --- |
| `dataSource` | `Array<Object>` | `[]` | *(Required)* Full dataset array to filter, sort, and paginate in-memory. |
| `columns` | `Array<ColumnConfig>` | `[]` | Declarative column configuration array. |
| `pagination` | `Object \| false` | `{ current: 1, pageSize: 10 }` | Local pagination configuration, or `false` to disable. |
| `defaultFilters` | `Object` | `{}` | The filters active when the table is mounted, by `dataIndex`: `{ queue: [{ operator: "exact", value: "core_async" }] }`, with the operators of [`filterType`](#filtering-system-filtertype--filteroperators). The user sees and removes them like the others. Later changes of the prop are ignored: change the `key` of the table to apply them. |
| `loading` | `boolean` | `false` | Shows loading spinner over table. |
| `title` | `ReactNode` | `undefined` | Header title string or component. |
| `subtitle` | `ReactNode` | `undefined` | Header subtitle description. |
| `onReload` | `Function` | `undefined` | Callback invoked when clicking the toolbar reload button. |
| `alert` | `ReactNode` | `null` | Shown above the rows, for example a request that failed. |
| `emptyText` | `ReactNode` | `undefined` | Shown when there are no rows, instead of "No data". Pass it only when `dataSource` is empty: a filter can also hide every row. |
| `onRow` | `(record, index, shownRows) => Object` | `undefined` | Ant Design `onRow` callback. `shownRows` are all the rows as the user sees them, filtered and sorted, of every page: what a shift+click needs to select from one row to another. |
| `rowSelection` | `Object` | `undefined` | Ant Design `rowSelection`: a column of checkboxes (see [Selecting rows](#selecting-rows-rowselection-bottombar)). Nothing changes for a table without it. |
| `bottomBar` | `ReactNode \| (shownRows) => ReactNode` | `null` | A strip under the rows. It never moves the rows when it appears. With `fillHeight` it stays in view at the bottom of the card, and in the document it comes before the rows, so the keyboard reaches it without going through them. Without `fillHeight` it stays in view at the bottom of the page while the rows continue below. |
| `renderRows` | `(shownRows) => ReactNode` | `null` | Draws the rows in another way, for example as cards. The table keeps its toolbar and its header, which still sorts and filters, and what the function returns goes under it. With `fillHeight` it has to scroll by itself (`flex: 1; min-height: 0; overflow-y: auto`). The spinner, the empty state and the checkboxes are up to it. There are no page buttons, so pass `pagination={false}`: otherwise the function gets only the rows of the first page (10 by default). The example is the grid of the file manager (`components/file-manager/files/FilesGrid.jsx`). |

### Selecting rows (`rowSelection`, `bottomBar`)

`BaseTable` hands `rowSelection` to the Ant Design table as it is; `LocalTable` adds `preserveSelectedRowKeys`, so the rows hidden by a filter, or on another page, stay selected. Pass `selectedRowKeys` and `onChange` (a controlled selection), and `getCheckboxProps` / `getTitleCheckboxProps` to give each checkbox an `aria-label`. Shift+click on the checkboxes is Ant Design's own.

The table does not hold the selection. `useSelection` (`@CoreBundle/components/selection/useSelection`) does, by key:

* it survives sorting, filters, reloads and everything else that renders the table again;
* a row that is no longer in the data leaves it for good. While the data is empty only because it is loading, pass `ready: false`, or a reload would clear it;
* `scope` says what the rows belong to (a folder): when it changes the selection starts from nothing.

The rest of `components/selection` goes with it, also for lists that are not tables (the book cards):

| Module | What it does |
| --- | --- |
| `SelectionBar` | The count, "Select all" / "Clear", the actions, and a cross that leaves the selection, as Escape does. On a phone (`compact`) it is one line with the actions in one menu. |
| `useBulkAction` | Runs one request per item, a few at a time, in one dialog: the confirmation (how many, the first names), the progress with "Stop", and what failed with the server's message and "Try again". It stops by itself at an error every other item would get too (no answer, `401`, `403`, `503`). `onFinish({ done, left })` runs once per run: load the list there, and keep `left` selected with `selection.finish(...)`. |

```jsx
const selection = useSelection(files, { scope: folder.id, ready: !loading });
const { run, dialog } = useBulkAction();

const remove = () => run({
    items: selection.items,
    atOnce: 2,
    task: file => api.delete(file.id), // no toast of its own
    noun: "file",
    past: "deleted",
    doing: count => `Deleting ${count} files`,
    nameOf: file => file.title,
    confirm: { title: `Delete ${selection.count} files?`, okText: "Delete", danger: true },
    onFinish: ({ done }) => {
        selection.finish(done.map(file => file.id));
        reload();
    },
});

// The page also renders {dialog}, anywhere: it holds the confirmation and the progress
<LocalTable
    dataSource={files}
    rowSelection={{ selectedRowKeys: [...selection.keys], onChange: selection.replace }}
    bottomBar={shown => selection.selecting && <SelectionBar
        label={`${selection.count} selected`}
        actions={[{ key: "delete", label: "Delete", icon: <DeleteOutlined />, danger: true, onClick: remove }]}
        onSelectAll={() => selection.add(shown.map(file => file.id))}
        onCancel={selection.stop}
    />}
/>
```

The files table (`components/file-manager/files/FilesTable.jsx`) is the complete example, with ctrl+click and shift+click on the rows. `selection.count` also counts the rows a filter hides: say so in the bar (`note`) when an action can reach them.

### Complete `LocalTable` Implementation

```jsx
import React, { useState, useEffect } from "react";
import { Tag } from "antd";
import LocalTable from "@CoreBundle/components/standard-table/LocalTable";

const PRIORITY_CATALOG = {
    high: { text: "High Priority", color: "red" },
    medium: { text: "Medium", color: "orange" },
    low: { text: "Low", color: "blue" },
};

export default function TaskLocalManager() {
    const [tasks, setTasks] = useState([]);
    const [loading, setLoading] = useState(false);

    const loadLocalTasks = () => {
        setLoading(true);
        setTimeout(() => {
            setTasks([
                { id: 1, task: "Configure Webpack", priority: "high", effort_hours: 4.5, deadline: "2026-10-15T10:00:00Z", completed: false },
                { id: 2, task: "Migrate Doctrine Paginator", priority: "medium", effort_hours: 2.0, deadline: "2026-10-12T18:00:00Z", completed: true },
                { id: 3, task: "Design Tracker UI", priority: "low", effort_hours: 6.0, deadline: "2026-10-20T12:00:00Z", completed: false },
                { id: 4, task: "Write Documentation", priority: "medium", effort_hours: 3.5, deadline: "2026-10-11T09:30:00Z", completed: true },
            ]);
            setLoading(false);
        }, 300);
    };

    useEffect(() => {
        loadLocalTasks();
    }, []);

    const columns = [
        {
            title: "Task ID",
            dataIndex: "id",
            width: 90,
            sorter: (a, b) => a.id - b.id,
            filterType: "number",
        },
        {
            title: "Task Description",
            dataIndex: "task",
            sorter: true,
            filterType: "text",
        },
        {
            title: "Priority",
            dataIndex: "priority",
            valueType: "tags",
            filterType: "tags",
            tagCatalog: PRIORITY_CATALOG,
        },
        {
            title: "Estimated Hours",
            dataIndex: "effort_hours",
            sorter: (a, b) => a.effort_hours - b.effort_hours,
            filterType: "number",
            filterOperators: ["eq", "gt", "lt", "between"],
        },
        {
            title: "Deadline",
            dataIndex: "deadline",
            valueType: "datetime",
            sorter: (a, b) => new Date(a.deadline) - new Date(b.deadline),
            filterType: "date",
        },
        {
            title: "State",
            dataIndex: "completed",
            render: (done) => (
                <Tag color={done ? "green" : "volcano"}>
                    {done ? "Resolved" : "Pending"}
                </Tag>
            ),
        },
    ];

    return (
        <LocalTable
            title="Local Task Registry"
            subtitle="Client-side filtered and sorted task backlog"
            columns={columns}
            dataSource={tasks}
            loading={loading}
            onReload={loadLocalTasks}
            pagination={{ pageSize: 5 }}
            fillHeight={false}
        />
    );
}
```

---

## 5. Column Parameters & Combinations Matrix

Below is a cheat sheet showing valid property combinations according to column intent:

| Use Case | Recommended Column Definition |
| --- | --- |
| **Numeric Primary Key** | `{ title: "ID", dataIndex: "id", width: 80, sorter: true, filterType: "number", filterOperators: ["eq", "gt", "lt"] }` |
| **Searchable Text Field** | `{ title: "Name", dataIndex: "name", sorter: true, filterType: "text", ellipsis: true }` |
| **Status Tag with Error Tooltip** | `{ title: "Status", dataIndex: "state", valueType: "tags", filterType: "tags", tagCatalog: STATUS_CATALOG, tooltipDataIndex: "error_log" }` |
| **Dynamic Tooltip Callback** | `{ title: "Code", dataIndex: "code", tooltip: (val, record) => \`Assigned to \${record.user}\` }` |
| **Random Color Hash Tags** | `{ title: "Tags", dataIndex: "tags", valueType: "tags", tagRandomColor: true }` |
| **Date Field with DateRange** | `{ title: "Created At", dataIndex: "created", valueType: "date", sorter: true, filterType: "date", filterOperators: ["dateRange", "dateExact"] }` |
| **Hidden Optional Column** | `{ title: "Internal Hash", dataIndex: "hash", hidden: true, filterType: "text" }` |
| **Fixed Action Column** | `{ title: "Action", dataIndex: "actions", fixed: "right", width: 100, render: (_, record) => <Button ... /> }` |

---

## 6. API Protocol & Parameter Serialization

When `RemoteTable` requests data, it passes a structured query parameter object to `fetchData`:

```json
{
  "pagination": {
    "current": 1,
    "pageSize": 20
  },
  "sorter": {
    "field": "title",
    "order": "ascend"
  },
  "filters": {
    "title": [
      { "operator": "like", "value": "Attack" }
    ],
    "num_episodes": [
      { "operator": "between", "value": [12, 26] }
    ],
    "status": [
      { "operator": "in", "value": ["watching", "completed"] }
    ]
  }
}
```

### Backend DQL / Repository Mapping

The backend `TableParameters` DTO decodes this payload directly. In Symfony:

* **`pagination`** determines `$qb->setFirstResult()` and `$qb->setMaxResults()`, or passes `new Window($offset, $limit)` to Doctrine 3.x `OffsetPaginator`.
* **`sorter`** maps `sorter.field` to configured `fieldMappings` in `TableConfiguration`.
* **`filters`** iterate over each rule array, transforming operators (`like`, `between`, `in`, `eq`) into safe parameterized DQL expressions (`$qb->andWhere(...)`).
