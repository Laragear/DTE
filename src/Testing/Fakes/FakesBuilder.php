<?php

namespace Laragear\Dte\Testing\Fakes;

/**
 * @require-extends \Illuminate\Support\Facades\Facade
 */
trait FakesBuilder
{
    /**
     * Bind the builder to a fake that captures state instead of persisting.
     *
     * @return FakeDocumentBuilder|static
     */
    public static function fake()
    {
        // A binding, not an instance, so every facade call and injection of the
        // builder gets a new fake, as builders keep the document being built.
        /** @var string $fakeClass */
        $fakeClass = static::$fakeClass;

        app()->bind(static::getFacadeAccessor(), $fakeClass);

        static::clearResolvedInstance(static::getFacadeAccessor());

        return app($fakeClass);
    }

    /**
     * Restore the original builder binding.
     */
    public static function restore(): void
    {
        static::clearResolvedInstances();

        app()->offsetUnset(static::getFacadeAccessor());
    }
}
