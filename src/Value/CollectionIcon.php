<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The fixed set of icons a collection can wear (docs/features/collections/types-and-look.md "Look"): Bootstrap Icons the
 * site loads already, the value is the icon's name. No emoji, no uploads.
 */
enum CollectionIcon: string
{
    case Collection = 'collection';
    case Heart = 'heart';
    case CardList = 'card-list';
    case Star = 'star';
    case Trophy = 'trophy';
    case Stopwatch = 'stopwatch';
    case House = 'house';
    case BoxSeam = 'box-seam';
    case Cart = 'cart';
    case Gift = 'gift';
    case Truck = 'truck';
    case Bookmark = 'bookmark';
    case Flag = 'flag';
    case Lightning = 'lightning';
    case Moon = 'moon';
    case Sun = 'sun';
    case Snow = 'snow';
    case Flower = 'flower1';
    case Tree = 'tree';
    case CupHot = 'cup-hot';
    case Palette = 'palette';
    case Archive = 'archive';
    case Check = 'check2-circle';
    case People = 'people';

    public function cssClass(): string
    {
        return 'bi bi-' . $this->value;
    }
}
