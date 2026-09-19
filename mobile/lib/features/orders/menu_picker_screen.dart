import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../domain/menu.dart';
import '../../providers.dart';

final menuSectionsProvider = FutureProvider.autoDispose<List<MenuSection>>(
  (ref) => ref.watch(menuRepositoryProvider).fetchDefaultMenuSections(),
);

class MenuPickerScreen extends ConsumerWidget {
  const MenuPickerScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final sectionsAsync = ref.watch(menuSectionsProvider);
    return Scaffold(
      appBar: AppBar(title: const Text('Προσθήκη')),
      body: sectionsAsync.when(
        loading: () => const Center(child: CircularProgressIndicator()),
        error: (err, _) => Center(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              const Text('Σφάλμα φόρτωσης μενού'),
              const SizedBox(height: 8),
              FilledButton(
                key: const Key('menu-retry'),
                onPressed: () => ref.invalidate(menuSectionsProvider),
                child: const Text('Δοκιμάστε ξανά'),
              ),
            ],
          ),
        ),
        data: (sections) => ListView(
          children: [
            for (final section in sections) ...[
              Padding(
                padding: const EdgeInsets.fromLTRB(16, 16, 16, 4),
                child: Text(section.name,
                    style: Theme.of(context).textTheme.titleMedium),
              ),
              for (final item in section.items)
                ListTile(
                  key: Key('menu-item-${item.id}'),
                  title: Text(item.name),
                  trailing: Text('€${item.price.toStringAsFixed(2)}'),
                  onTap: () => Navigator.of(context).pop(item),
                ),
            ],
          ],
        ),
      ),
    );
  }
}
