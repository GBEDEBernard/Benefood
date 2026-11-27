import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'package:beninfood/shared/widgets/state_widgets.dart';

void main() {
  testWidgets('ListSkeleton ne répète pas de spinner dans ses lignes', (
    tester,
  ) async {
    await tester.pumpWidget(
      const MaterialApp(home: Scaffold(body: ListSkeleton(itemCount: 6))),
    );

    expect(find.byType(ListSkeleton), findsOneWidget);
    expect(find.byType(CircularProgressIndicator), findsNothing);
  });
}
