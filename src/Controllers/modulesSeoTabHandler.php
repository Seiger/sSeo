<?php

use Seiger\sCommerce\Controllers\TabProductController;
use Seiger\sSeo\Facades\sSeo;
use Seiger\sSeo\Support\ResourceSeoAccess;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

switch (request()->input('get')) {
    case 'sseoproduct':
        $requestId = (int)request()->input('i', 0);
        if (!(new ResourceSeoAccess(evo()))->allows(request()->input('i'), 'product')) {
            throw new AccessDeniedHttpException();
        }
        $iUrl = trim($iUrl) ?: '&i=0';

        $result = (new TabProductController())->content($requestId);
        $tabs = $result['tabs'] ?? [];

        evo()->documentObject['type'] = 'product';
        if (!empty($result['data']['product'])) {
            evo()->documentObject = array_merge(evo()->documentObject, $result['data']['product']->toArray());
        }
        if (!empty($result['data']['item'])) {
            evo()->documentObject = array_merge(evo()->documentObject, $result['data']['item']->toArray());
        }

        $data = sSeo::resourceSeoFields($requestId, 'product', ['base'])['base'] ?? [];
        $data['id'] = evo()->documentObject['id'] = $requestId;
        $data['type'] = evo()->documentObject['type'] = 'product';
        $data['pagetitle'] = evo()->documentObject['pagetitle'] = $result['data']['item']->pagetitle ?? '';

        $_SESSION['itemname'] = $data['pagetitle'];
        $_SESSION['itemaction'] = 'Editing SEO Tab';
        break;
}
