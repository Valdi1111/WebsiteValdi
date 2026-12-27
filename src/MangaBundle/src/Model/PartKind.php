<?php

namespace App\MangaBundle\Model;

enum PartKind: string
{
    case Volume = 'volume';
    case Chapter = 'chapter';
}
