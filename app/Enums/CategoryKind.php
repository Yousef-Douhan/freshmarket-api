<?php

namespace App\Enums;

enum CategoryKind: string
{
    case Vegetables = 'vegetables';
    case Fruits = 'fruits';
    case Leafy = 'leafy';
    case Other = 'other';
}
