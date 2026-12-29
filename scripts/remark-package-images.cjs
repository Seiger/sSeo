/**
 * Resolve screenshots even inside list items. Keep package Markdown relative
 * for dDocs and distinguish identically named files from different branches.
 */
function remarkPackageImages(line) {
    const urls = new Map(Object.entries(line.images).map(([asset, filename]) =>
        ['../' + asset, '/img/' + filename]));
    return function visit(node) {
        if (node.type === 'image' && urls.has(node.url)) node.url = urls.get(node.url);
        node.children?.forEach(visit);
    };
}

module.exports = remarkPackageImages;
