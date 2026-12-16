<?php
    /*
     * Draws the template of a part an extension adds to a page of the core,
     * or the notice that stands in its place when the template throws.
     * App\Services\Extensions\ExtensionParts hands it the drawing.
     */
    echo $__extensionPart(\Illuminate\Support\Arr::except(get_defined_vars(), ['__path', '__data', '__extensionPart']));
?>
