<?php

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\TwigFunction;

class RenderTemplateEnvironmentTest extends TestCase
{
    public function testRepeatedRendersUseTheConfiguredEnvironment(): void
    {
        global $twig;
        $previous = $twig;
        try {
            // Check identity even on Twig versions predating the clone deprecation.
            $twig = new Environment(new ArrayLoader([
                'identity.twig' => '{{ environment_id() }} {{ name }}',
            ]));
            $twig->addFunction(new TwigFunction('environment_id', 'spl_object_id', [
                'needs_environment' => true,
            ]));

            foreach (['Alice', 'Bob'] as $name) {
                $this->assertSame(
                    spl_object_id($twig) . ' ' . $name,
                    \Tina4\renderTemplate('identity.twig', ['name' => $name])
                );
            }
        } finally {
            $twig = $previous;
        }
    }
}
